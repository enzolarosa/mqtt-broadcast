<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Supervisors;

use Closure;
use enzolarosa\MqttBroadcast\Contracts\Pausable;
use enzolarosa\MqttBroadcast\Contracts\Restartable;
use enzolarosa\MqttBroadcast\Contracts\Terminable;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\ListensForSignals;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use enzolarosa\MqttBroadcast\Support\ConfirmingClient;
use enzolarosa\MqttBroadcast\Support\MemoryManager;
use enzolarosa\MqttBroadcast\Support\MessageCounter;
use enzolarosa\MqttBroadcast\Support\MessageInbox;
use enzolarosa\MqttBroadcast\Support\MessageLog;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use enzolarosa\MqttBroadcast\Support\TopicWatch;
use Exception;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpMqtt\Client\Contracts\MqttClient as MqttClientContract;
use PhpMqtt\Client\MqttClient;
use Throwable;

/**
 * Supervisor for managing a single MQTT broker connection.
 *
 * Inspired by Laravel Horizon's Supervisor pattern, this class handles:
 * - MQTT client lifecycle (connect, disconnect, reconnect)
 * - Message subscription and processing
 * - Heartbeat updates for health monitoring
 * - Graceful pause/resume/termination
 *
 * It runs in a process of its own, started by MasterSupervisor.
 * Exceptions are caught and passed to the output callback, allowing the caller
 * to decide on error reporting/logging strategy (no automatic report() calls).
 *
 * @see MasterSupervisor
 */
class BrokerSupervisor implements Pausable, Restartable, Terminable
{
    use ListensForSignals;

    /**
     * The MQTT client instance.
     */
    protected ?MqttClient $client = null;

    /**
     * Indicates if the supervisor is currently working.
     */
    protected bool $working = true;

    /**
     * Indicates if the connection is paused on every server.
     */
    protected bool $connectionPaused = false;

    /**
     * Exit code of the process, once it has to stop.
     */
    protected ?int $exitCode = null;

    /**
     * Seconds to listen in one pass. Zero returns as soon as nothing arrives.
     */
    protected float $listenFor = 0;

    protected MessageInbox $inbox;

    protected MessageLog $log;

    protected TopicWatch $watch;

    protected MessageCounter $counter;

    /**
     * Number of consecutive connection failures.
     */
    protected int $retryCount = 0;

    /**
     * Maximum number of consecutive failures before action.
     */
    protected int $maxRetries;

    /**
     * Whether to terminate supervisor after max retries reached.
     */
    protected bool $terminateOnMaxRetries;

    /**
     * Timestamp of last retry attempt.
     */
    protected float $lastRetryAt = 0;

    /**
     * Current retry delay in seconds (exponential backoff).
     */
    protected int $retryDelay = 1;

    /**
     * Maximum retry delay in seconds.
     */
    protected int $maxRetryDelay;

    /**
     * Timestamp when connection failures started.
     * Used to track total failure duration for circuit breaker.
     */
    protected float $firstFailureAt = 0;

    /**
     * Maximum duration in seconds to keep retrying before giving up.
     * After this duration of continuous failures, supervisor terminates.
     */
    protected int $maxFailureDuration;

    /**
     * Memory manager for GC and threshold monitoring.
     */
    protected MemoryManager $memoryManager;

    /**
     * Create a new broker supervisor instance.
     *
     * @param  string  $brokerName  Unique broker identifier
     * @param  string  $connection  MQTT connection name from config
     * @param  BrokerRepository  $repository  Repository for broker persistence
     * @param  MqttClientFactory  $clientFactory  Factory for creating MQTT clients
     * @param  Closure|null  $output  Optional callback for output messages (type, line)
     * @param  array|null  $options  Optional configuration overrides
     *
     * @throws InvalidArgumentException If configuration values are invalid
     */
    public function __construct(
        protected string $brokerName,
        protected string $connection,
        protected BrokerRepository $repository,
        protected MqttClientFactory $clientFactory,
        protected ?Closure $output = null,
        ?array $options = null
    ) {
        // Load reconnection settings from config or options (env values arrive as strings)
        $this->maxRetries = (int) ($options['max_retries'] ??
            config("mqtt-broadcast.connections.{$connection}.max_retries") ??
            config('mqtt-broadcast.defaults.connection.max_retries', 20));

        $this->terminateOnMaxRetries = (bool) ($options['terminate_on_max_retries'] ??
            config("mqtt-broadcast.connections.{$connection}.terminate_on_max_retries") ??
            config('mqtt-broadcast.defaults.connection.terminate_on_max_retries', false));

        $this->maxRetryDelay = (int) ($options['max_retry_delay'] ??
            config("mqtt-broadcast.connections.{$connection}.max_retry_delay") ??
            config('mqtt-broadcast.defaults.connection.max_retry_delay', 60));

        // Load maximum failure duration (circuit breaker timeout)
        // Check per-connection override first, then global default
        $this->maxFailureDuration = (int) ($options['max_failure_duration'] ??
            config("mqtt-broadcast.connections.{$connection}.max_failure_duration") ??
            config('mqtt-broadcast.defaults.connection.max_failure_duration', 3600));

        // Validate configuration values
        $this->validateReconnectionConfig();

        $this->memoryManager = new MemoryManager(
            output: fn (string $type, string $message) => $this->output($type, "[$this->brokerName] $message"),
            onRestart: fn () => $this->restart()
        );
        $this->inbox = new MessageInbox($this->connection);
        $this->log = new MessageLog;
        $this->watch = new TopicWatch($this->connection);
        $this->counter = new MessageCounter($this->connection, app(MessageCountRepository::class));

        // Register this broker in the database
        // This ensures the broker is tracked for health monitoring and terminate commands
        // Following Horizon pattern: supervisor self-registers on instantiation
        $this->repository->create($this->brokerName, $this->connection);
    }

    /**
     * Listen until the process has to stop.
     *
     * @return int The exit code
     */
    public function run(): int
    {
        $this->listenForSignals();
        // Ctrl+C reaches this process too, but the master supervisor decides when it stops
        pcntl_signal(SIGINT, SIG_IGN);
        $this->listenFor = 1;
        $parent = posix_getppid();

        while (true) {
            $startedAt = microtime(true);
            $this->processPendingSignals();

            // Without its parent nothing would stop this process
            if ($this->exitCode === null && posix_getppid() !== $parent) {
                $this->terminate();
            }

            if ($this->exitCode !== null) {
                return $this->exitCode;
            }

            $this->checkConnectionPause();
            $this->isWorking() ? $this->monitor() : $this->heartbeat();

            // Paused, or waiting to connect again
            usleep((int) max(0, 1_000_000 * (1 - (microtime(true) - $startedAt))));
        }
    }

    /**
     * Monitor this broker supervisor.
     *
     * One pass of the loop.
     * Handles connection, message processing, and heartbeat updates.
     * Implements exponential backoff retry logic for connection failures.
     */
    public function monitor(): void
    {
        if (! $this->isWorking()) {
            return;
        }

        if (! $this->memoryManager->tick()) {
            return;
        }

        // Handle connection phase with retry logic
        if (! $this->client || ! $this->client->isConnected()) {
            // Check if we should retry based on backoff logic
            if (! $this->shouldRetry()) {
                // Still in backoff window, skip this iteration
                return;
            }

            try {
                $this->connect();
                $this->onConnectSuccess();
            } catch (Throwable $e) {
                // Connection failed - apply backoff
                $this->onConnectFailure($e);

                return;
            }
        }

        // At this point, client should be connected
        // Handle message processing and heartbeat
        try {
            $this->releaseMessages();
            $this->receiveMessages($this->client);
        } catch (Throwable $e) {
            // Operational error (not connection) - log and attempt reconnect
            $this->output('error', sprintf('[%d] %s', $e->getCode(), $e->getMessage()));

            // Mark client as disconnected to trigger reconnection
            $this->client = null;

            return;
        }

        $this->log->flush();
        $this->watch->save();
        $this->counter->save();

        try {
            $this->heartbeat();
        } catch (Throwable $e) {
            // Messages can still be received while the database is down
            $this->output('error', sprintf('[%d] %s', $e->getCode(), $e->getMessage()));
        }
    }

    /**
     * Pause the supervisor.
     *
     * Stops processing MQTT messages but keeps the connection alive.
     * The monitor() method will return early when paused.
     */
    public function pause(): void
    {
        $this->working = false;

        // An idle connection would be dropped by the broker, while a closed one lets it keep messages for a persistent session
        $this->disconnect();
        $this->repository->setWorking($this->brokerName, false);
    }

    /**
     * Continue the supervisor.
     *
     * Resumes processing MQTT messages after being paused.
     */
    public function continue(): void
    {
        $this->working = true;
        $this->repository->setWorking($this->brokerName, $this->isWorking());
    }

    /**
     * Follow a pause of the connection, which can come from any server or the dashboard.
     */
    public function checkConnectionPause(): void
    {
        try {
            $paused = $this->repository->isConnectionPaused($this->connection);

            if ($paused === $this->connectionPaused) {
                return;
            }

            if ($paused) {
                $this->disconnect();
            }

            $this->repository->setWorking($this->brokerName, $this->working && ! $paused);
            $this->connectionPaused = $paused;
            $this->output('info', $paused ? 'The connection is paused' : 'The connection continues');
        } catch (Throwable $e) {
            // Messages can still be received while the database is down
            $this->output('error', sprintf('[%d] %s', $e->getCode(), $e->getMessage()));
        }
    }

    /**
     * Terminate the supervisor.
     *
     * Performs graceful shutdown:
     * 1. Stops accepting new messages
     * 2. Disconnects from MQTT broker
     * 3. Removes broker record from repository
     *
     * Disconnect errors are silently swallowed to ensure cleanup completes.
     *
     * @param  int  $status  Exit status code (unused, for interface compatibility)
     */
    public function terminate($status = 0): void
    {
        $this->working = false;

        $this->inbox->release();

        if ($this->inbox->count() > 0) {
            $this->output('error', sprintf('Stopped with %d messages that the queue did not take', $this->inbox->count()));
        }

        $this->disconnect();

        $this->log->flush();
        $this->watch->save(force: true);
        $this->counter->save(force: true);
        $this->exitCode = $status;

        // Remove broker record from database
        $this->repository->delete($this->brokerName);
    }

    /**
     * Stop this process. The master supervisor starts a new one.
     */
    public function restart(): void
    {
        $this->terminate();
    }

    /**
     * Check if the supervisor is currently working.
     *
     * @return bool True if the supervisor is active and processing messages
     */
    public function isWorking(): bool
    {
        return $this->working && ! $this->connectionPaused;
    }

    /**
     * Prove that the supervisor is alive.
     */
    public function heartbeat(): void
    {
        $this->repository->touch($this->brokerName, $this->memoryManager->getMemoryStats()['current_mb']);
    }

    protected function disconnect(): void
    {
        if ($this->client?->isConnected()) {
            try {
                $this->client->disconnect();
            } catch (Throwable $e) {
                // The connection is given up anyway
            }
        }

        $this->client = null;
    }

    /**
     * Validate reconnection configuration values.
     *
     * @throws InvalidArgumentException If any value is invalid
     */
    protected function validateReconnectionConfig(): void
    {
        if ($this->maxRetries < 1) {
            throw new InvalidArgumentException('max_retries must be at least 1');
        }

        if ($this->maxRetryDelay < 1) {
            throw new InvalidArgumentException('max_retry_delay must be at least 1');
        }

        if ($this->maxFailureDuration < 1) {
            throw new InvalidArgumentException('max_failure_duration must be at least 1');
        }

        if (! is_bool($this->terminateOnMaxRetries)) {
            throw new InvalidArgumentException('terminate_on_max_retries must be boolean');
        }
    }

    /**
     * Read everything the broker has sent, for at most half a second.
     *
     * One loopOnce() call is not enough: over TLS it reads a single record,
     * which is often a single message.
     */
    protected function receiveMessages(MqttClient $client): void
    {
        $startedAt = microtime(true);

        do {
            $receivedBytes = $client->getReceivedBytes();
            $client->loopOnce($startedAt);
            $idle = $client->getReceivedBytes() === $receivedBytes;

            if ($idle && $this->listenFor > 0) {
                usleep(20_000);
            }
        } while (microtime(true) - $startedAt < ($idle ? $this->listenFor : max($this->listenFor, 0.5)));
    }

    /**
     * Check if we should retry connection based on exponential backoff
     * and total failure duration (circuit breaker).
     *
     * @return bool True if enough time has passed since last retry
     */
    protected function shouldRetry(): bool
    {
        $now = microtime(true);

        // Check total failure duration (circuit breaker)
        if ($this->firstFailureAt > 0) {
            $failureDuration = $now - $this->firstFailureAt;

            if ($failureDuration >= $this->maxFailureDuration) {
                $this->output('error', sprintf(
                    'Connection failed for %.0f seconds (threshold: %d seconds). Giving up and terminating supervisor.',
                    $failureDuration,
                    $this->maxFailureDuration
                ));

                // Terminate supervisor - process manager will restart if configured
                $this->terminate(1);

                return false;
            }
        }

        // First attempt or enough time has passed since last retry
        if ($this->lastRetryAt === 0.0 || ($now - $this->lastRetryAt) >= $this->retryDelay) {
            return true;
        }

        return false;
    }

    /**
     * Handle successful connection.
     *
     * Resets retry state when connection is established successfully.
     */
    protected function onConnectSuccess(): void
    {
        // Only reset if we had failures before
        if ($this->retryCount > 0) {
            $this->output('info', 'Connection restored successfully');

            // Topics can only be silent from now on
            $this->repository->setWorking($this->brokerName, true);
        }

        $this->retryCount = 0;
        $this->retryDelay = 1;
        $this->lastRetryAt = 0;
        $this->firstFailureAt = 0; // Reset circuit breaker
    }

    /**
     * Handle connection failure with exponential backoff.
     *
     * Increments retry count and applies exponential backoff delay.
     * After max retries, either terminates or resets with long pause.
     *
     * @param  Throwable  $e  The exception that caused the failure
     */
    protected function onConnectFailure(Throwable $e): void
    {
        $this->retryCount++;
        $this->lastRetryAt = microtime(true);

        // Track when failures started (for circuit breaker)
        if ($this->firstFailureAt === 0.0) {
            $this->firstFailureAt = microtime(true);
        }

        // Exponential backoff: 1s, 2s, 4s, 8s, 16s, 32s, 60s (max)
        $this->retryDelay = min(
            (int) pow(2, $this->retryCount - 1),
            $this->maxRetryDelay
        );

        $this->output('error', sprintf(
            'Connection failed (attempt %d/%d): %s. Retrying in %ds...',
            $this->retryCount,
            $this->maxRetries,
            $e->getMessage(),
            $this->retryDelay
        ));

        // Check if max retries reached
        if ($this->retryCount >= $this->maxRetries) {
            if ($this->terminateOnMaxRetries) {
                // Hard terminate (fail-fast for MasterSupervisor)
                $this->output('error', sprintf(
                    'Max retries (%d) exceeded. Terminating supervisor.',
                    $this->maxRetries
                ));

                $this->terminate(1);
            } else {
                // Soft limit: reset cycle with long pause (backward compatible)
                $this->output('error', sprintf(
                    'Max retries (%d) exceeded. Pausing for %d seconds before reset...',
                    $this->maxRetries,
                    $this->maxRetryDelay
                ));

                $this->retryCount = 0;
                $this->retryDelay = $this->maxRetryDelay;
            }
        }
    }

    /**
     * Connect to MQTT broker and subscribe to topics.
     *
     * Creates a new MQTT client using the factory, connects to the broker,
     * and subscribes to all topics matching the configured prefix pattern.
     *
     * @throws Exception If connection or subscription fails
     */
    protected function connect(): void
    {
        $this->output('info', "Connecting to broker: {$this->connection}...");

        $config = config("mqtt-broadcast.connections.{$this->connection}");
        $group = $this->group($config);
        $clientId = $config['clientId'] ?? null;

        // The broker keeps sending to the session of a process that is gone, so a session
        // is only kept when exactly one process can come back for it
        $cleanSession = $group !== null || ! $clientId ? true : null;

        if ($group !== null && $clientId) {
            $clientId = "{$clientId}-{$this->brokerName}";
        }

        $this->client = $this->clientFactory->create($this->connection, $clientId);

        $connectionInfo = $this->clientFactory->getConnectionSettings($this->connection, $cleanSession);

        // Registered before connecting: the broker can send queued messages before
        // it confirms the subscription, and a subscription callback would miss them
        $this->client->registerMessageReceivedEventHandler(
            function (MqttClientContract $client, string $topic, string $message) {
                $this->handleMessage($topic, $message, $client instanceof ConfirmingClient ? $client->holdConfirmation() : null);
            }
        );

        $this->inbox->reconnected(resends: ! $connectionInfo['cleanSession']);

        $this->client->connect(
            $connectionInfo['settings'],
            $connectionInfo['cleanSession']
        );

        $this->output('info', '✓ Connected successfully');

        // Get subscription configuration
        $prefix = $config['prefix'] ?? '';
        $qos = (int) ($config['qos'] ?? 0);

        // Subscribe to all topics under prefix
        $topic = $prefix === '' ? '#' : $prefix.'#';

        if ($group !== null) {
            $topic = "\$share/{$group}/{$topic}";
        }

        $this->client->subscribe($topic, null, $qos);

        $this->output('info', sprintf('✓ Subscribed to topic: %s (QoS: %d)', $topic, $qos));
        $this->output('info', '✓ Ready to receive messages');
    }

    /**
     * The group in which the broker sends each message to one process only.
     *
     * @param  array<string, mixed>  $config
     */
    protected function group(array $config): ?string
    {
        // Null for a string that is not a boolean: the name of a group
        $shared = filter_var($config['shared'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($shared === null) {
            return $config['shared'];
        }

        if (! $shared && (int) ($config['processes'] ?? 1) <= 1) {
            return null;
        }

        // Applications and environments that use the same broker must not take each other's messages,
        // and neither must servers, unless they share them
        return Str::slug(implode('-', [config('app.name'), config('app.env'), $this->connection, $shared ? '' : ProcessIdentifier::hostname()]));
    }

    /**
     * Handle received MQTT message.
     *
     * @param  string  $topic  The MQTT topic
     * @param  string  $message  The message payload
     * @param  Closure|null  $confirm  Confirms the message to the broker
     */
    protected function handleMessage(string $topic, string $message, ?Closure $confirm = null): void
    {
        $this->output('info', sprintf('📨 Message received on topic [%s] (%d bytes)', $topic, mb_strlen($message, '8bit')));

        $this->counter->add($topic);
        $this->watch->seen($topic);

        if (config('mqtt-broadcast.logs.enable')) {
            $this->log->add($this->connection, $topic, $message);
        }

        $holding = $this->inbox->count() > 0;
        $this->inbox->receive($topic, $message, $confirm);

        if (! $holding && $this->inbox->count() > 0) {
            $this->output('error', 'The queue cannot be reached. Messages are kept until it is back');
        }
    }

    protected function releaseMessages(): void
    {
        if ($this->inbox->count() === 0) {
            return;
        }

        $this->inbox->release();

        if ($this->inbox->count() === 0) {
            $this->output('info', 'The queue is back, and has all messages');
        }
    }

    /**
     * Output a message via the callback.
     *
     * Calls the output callback if provided. Used for logging and
     * console output without coupling the supervisor to specific
     * logging implementations.
     *
     * @param  string  $type  Message type (info, error, etc.)
     * @param  string  $line  Message content
     */
    protected function output(string $type, string $line): void
    {
        if ($this->output) {
            call_user_func($this->output, $type, $line);
        }
    }
}
