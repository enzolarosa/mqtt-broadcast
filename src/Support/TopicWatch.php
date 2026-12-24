<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpMqtt\Client\Subscription;
use Throwable;

/**
 * Remembers when the topics that must not go silent last had a message.
 */
class TopicWatch
{
    protected const SAVE_EVERY = 10;

    /** @var array<int|string, Subscription> */
    protected array $filters = [];

    /** @var array<string, int> */
    protected array $seen = [];

    protected int $savedAt = 0;

    public function __construct(protected string $connection)
    {
        foreach (array_keys(config("mqtt-broadcast.alerts.silent.{$connection}", [])) as $filter) {
            $this->filters[$filter] = new Subscription((string) $filter);
        }
    }

    /**
     * The first configured filter that matches a topic.
     */
    public function filterFor(string $topic): ?string
    {
        foreach ($this->filters as $filter => $subscription) {
            if ($subscription->matchesTopic($topic)) {
                return (string) $filter;
            }
        }

        return null;
    }

    public function seen(string $topic): void
    {
        if ($this->filters !== [] && (isset($this->seen[$topic]) || $this->filterFor($topic) !== null)) {
            $this->seen[$topic] = time();
        }
    }

    public function save(bool $force = false): void
    {
        if ($this->seen === [] || (! $force && time() - $this->savedAt < self::SAVE_EVERY)) {
            return;
        }

        $rows = [];

        foreach ($this->seen as $topic => $time) {
            $rows[] = [
                'connection' => $this->connection,
                'topic' => mb_substr((string) $topic, 0, 255),
                'last_message_at' => Carbon::createFromTimestamp($time, config('app.timezone'))->toDateTimeString(),
            ];
        }

        $this->seen = [];
        $this->savedAt = time();

        try {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('mqtt_topics')->upsert($chunk, ['connection', 'topic'], ['last_message_at']);
            }
        } catch (Throwable $e) {
            // Receiving messages matters more
            report($e);
        }
    }
}
