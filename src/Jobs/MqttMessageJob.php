<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Jobs;

use enzolarosa\MqttBroadcast\Exceptions\MqttBroadcastException;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\MqttBroadcast;
use enzolarosa\MqttBroadcast\Support\MessageLog;
use enzolarosa\MqttBroadcast\Support\RateLimitService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use PhpMqtt\Client\MqttClient;
use Throwable;

class MqttMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Seconds to wait for the broker to confirm a QoS 1 or 2 message.
     */
    protected const CONFIRMATION_TIMEOUT = 10;

    protected int $cachedQos;

    protected bool $cachedRetain;

    /**
     * The failed job that this job retries.
     */
    protected ?string $failedJobId = null;

    public function __construct(
        protected string $topic,
        protected mixed $message,
        protected ?string $broker = 'default',
        protected ?int $qos = null,
        protected bool $cleanSession = true,
    ) {
        // Validation is now handled by MqttClientFactory in handle()
        // This allows the job to be dispatched successfully and fail
        // with proper exception handling in the worker

        // Cache config values to avoid repeated calls in handle()
        $this->cachedQos = $this->qos ?? (int) config('mqtt-broadcast.connections.'.$this->broker.'.qos', 0);
        $this->cachedRetain = config('mqtt-broadcast.connections.'.$this->broker.'.retain', false);

        $queue = config('mqtt-broadcast.queue.name');
        $connection = config('mqtt-broadcast.queue.connection');

        if ($queue) {
            $this->onQueue($queue);
        }

        if ($connection) {
            $this->onConnection($connection);
        }
    }

    /**
     * Mark this job as the retry of a failed job, which is removed once the message is delivered.
     */
    public function retryOf(string $failedJobId): static
    {
        $this->failedJobId = $failedJobId;

        return $this;
    }

    public function handle(): void
    {
        // Already delivered by another retry, or deleted by the user
        if ($this->failedJobId !== null && ! $this->failedJob()) {
            return;
        }

        if ($this->throttled()) {
            return;
        }

        // Fail-fast: If connection config is invalid, fail immediately
        // without retrying (config errors won't fix themselves)
        try {
            $mqtt = $this->mqtt();
        } catch (MqttBroadcastException $e) {
            // Configuration error - fail the job without retry
            $this->fail($e);

            return;
        }

        try {
            if (! $mqtt->isConnected()) {
                $mqtt->connect();
            }

            if (! is_string($this->message)) {
                $this->message = json_encode($this->message, JSON_THROW_ON_ERROR);
            }

            $topic = MqttBroadcast::getTopic($this->topic, $this->broker);

            $mqtt->publish(
                $topic,
                $this->message,
                $this->cachedQos,
                $this->cachedRetain,
            );

            if ($this->cachedQos > 0) {
                $this->waitForConfirmation($mqtt);
            }
        } finally {
            if ($mqtt->isConnected()) {
                $mqtt->disconnect();
            }
        }

        $this->failedJob()?->delete();

        if (config('mqtt-broadcast.logs.enable')) {
            $log = new MessageLog;
            $log->add($this->broker, $topic, $this->message, published: true);
            $log->flush();
        }
    }

    /**
     * Handle a job failure.
     *
     * Called automatically by Laravel when the job exhausts all retries
     * or when $this->fail() is called explicitly.
     * Persists the failure to the mqtt_failed_jobs table for DLQ tracking.
     */
    public function failed(Throwable $exception): void
    {
        if ($failedJob = $this->failedJob()) {
            $failedJob->update([
                'exception' => (string) $exception,
                'failed_at' => now(),
                'retried_at' => null,
            ]);

            return;
        }

        FailedMqttJob::create([
            'broker' => $this->broker ?? 'default',
            'topic' => $this->topic,
            'message' => $this->message,
            'qos' => $this->cachedQos,
            'retain' => $this->cachedRetain,
            'exception' => (string) $exception,
            'failed_at' => now(),
        ]);
    }

    /**
     * Wait until the broker has confirmed the message: QoS 2 is only delivered after a second handshake.
     *
     * @throws MqttBroadcastException If the broker does not confirm in time
     */
    protected function waitForConfirmation(MqttClient $mqtt): void
    {
        $startedAt = microtime(true);

        $mqtt->loop(false, true, self::CONFIRMATION_TIMEOUT);

        if (microtime(true) - $startedAt > self::CONFIRMATION_TIMEOUT) {
            throw new MqttBroadcastException(sprintf(
                'The broker did not confirm the message on topic [%s] within %d seconds.',
                $this->topic,
                self::CONFIRMATION_TIMEOUT
            ));
        }
    }

    /**
     * Apply the 'throttle' strategy: postpone the message when the rate limit is reached.
     *
     * The 'reject' strategy is enforced when publishing, before the job is dispatched.
     *
     * @return bool True if the message was postponed
     */
    protected function throttled(): bool
    {
        if (config('mqtt-broadcast.rate_limiting.strategy', 'reject') !== 'throttle') {
            return false;
        }

        $rateLimiter = app(RateLimitService::class);

        if ($rateLimiter->allows($this->broker)) {
            $rateLimiter->hit($this->broker);

            return false;
        }

        // Without a queue there is nothing to postpone the message to
        if ($this->job === null || $this->job instanceof SyncJob) {
            throw $rateLimiter->exceeded($this->broker);
        }

        // A new job instead of release(), which would use up the attempts of this one
        $postponed = clone $this;
        $postponed->job = null;

        dispatch($postponed->delay(max(1, $rateLimiter->availableIn($this->broker))));

        return true;
    }

    protected function failedJob(): ?FailedMqttJob
    {
        return $this->failedJobId === null
            ? null
            : FailedMqttJob::where('external_id', $this->failedJobId)->first();
    }

    /**
     * Create and configure MQTT client using factory.
     *
     * @throws MqttBroadcastException If connection config is invalid
     */
    private function mqtt(): MqttClient
    {
        $factory = app(MqttClientFactory::class);

        // Create client with random UUID to avoid conflicts with listener
        // Listener uses fixed clientId from config, publisher uses random UUID
        $publisherClientId = \Illuminate\Support\Str::uuid()->toString();

        $client = $factory->create($this->broker, $publisherClientId);

        // Get connection settings for authentication
        $connectionInfo = $factory->getConnectionSettings(
            $this->broker,
            $this->cleanSession
        );

        // Connect with authentication if required
        if ($connectionInfo['settings']) {
            $client->connect(
                // Large messages are cut off on a non-blocking socket
                $connectionInfo['settings']->useBlockingSocket(true),
                $connectionInfo['cleanSession']
            );
        }

        return $client;
    }
}
