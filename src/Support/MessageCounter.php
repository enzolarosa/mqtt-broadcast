<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Throwable;

/**
 * Counts received messages in memory and saves the totals now and then, so that it works without the message log.
 */
class MessageCounter
{
    /**
     * Topics counted per hour. Messages on more topics than this only count for the connection.
     */
    protected const MAX_TOPICS = 1000;

    protected const SAVE_CONNECTION_EVERY = 10;

    protected const SAVE_TOPICS_EVERY = 60;

    /** @var array<int, array{int, int}> The number and the time of the last message, by minute */
    protected array $minutes = [];

    /** @var array<int, array<array-key, array{int, int}>> The same, by hour and topic */
    protected array $hours = [];

    /** @var array<array-key, true> */
    protected array $topics = [];

    protected int $topicsOf = 0;

    protected int $connectionSavedAt = 0;

    protected int $topicsSavedAt = 0;

    public function __construct(
        protected string $connection,
        protected MessageCountRepository $repository
    ) {}

    public function add(string $topic): void
    {
        $now = time();
        $minute = $now - $now % 60;
        $hour = $now - $now % 3600;

        $this->minutes[$minute] = [($this->minutes[$minute][0] ?? 0) + 1, $now];

        if ($hour !== $this->topicsOf) {
            $this->topicsOf = $hour;
            $this->topics = [];
        }

        if (isset($this->topics[$topic]) || count($this->topics) < self::MAX_TOPICS) {
            $this->topics[$topic] = true;
            $this->hours[$hour][$topic] = [($this->hours[$hour][$topic][0] ?? 0) + 1, $now];
        }
    }

    public function save(bool $force = false): void
    {
        try {
            if ($this->minutes !== [] && ($force || time() - $this->connectionSavedAt >= self::SAVE_CONNECTION_EVERY)) {
                $this->connectionSavedAt = time();

                foreach ($this->minutes as $minute => $count) {
                    $this->repository->add($this->connection, $minute, ['' => $count]);
                    unset($this->minutes[$minute]);
                }
            }

            if ($this->hours !== [] && ($force || time() - $this->topicsSavedAt >= self::SAVE_TOPICS_EVERY)) {
                $this->topicsSavedAt = time();

                foreach ($this->hours as $hour => $counts) {
                    $this->repository->add($this->connection, $hour, $counts);
                    unset($this->hours[$hour]);
                }
            }
        } catch (Throwable $e) {
            // What was not saved stays in memory for the next time
            report($e);
        }
    }
}
