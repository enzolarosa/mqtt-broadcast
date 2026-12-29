<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Jobs;

use DateTimeInterface;
use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delete the records that are older than the configured number of hours.
 */
class TrimJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    protected const CHUNK = 5000;

    /**
     * Seconds to delete for. The next job continues with what is left.
     */
    protected const TIME_LIMIT = 30;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(config('mqtt-broadcast.logs.queue'));
    }

    public function handle(MessageCountRepository $counts): void
    {
        $deadline = now()->addSeconds(self::TIME_LIMIT);

        BrokerProcess::query()->where('last_heartbeat_at', '<', now()->subDay())->delete();

        // A config that was published by an older version does not have this key
        if ($hours = (int) config('mqtt-broadcast.trim.counts', 192)) {
            $before = now()->subHours($hours);

            $this->trim(fn (int $limit) => $counts->deleteBefore($before, $limit), $deadline);
        }

        if ($hours = (int) config('mqtt-broadcast.trim.failed')) {
            $before = now()->subHours($hours);

            // A message that was retried recently may still wait in the queue
            $this->trim(fn (int $limit) => FailedMqttJob::query()
                ->where('failed_at', '<', $before)
                ->where(fn (Builder $query) => $query->whereNull('retried_at')->orWhere('retried_at', '<', $before))
                ->orderBy('failed_at')
                ->limit($limit)
                ->delete(), $deadline);
        }

        if ($hours = (int) config('mqtt-broadcast.trim.messages')) {
            $before = now()->subHours($hours);

            $this->trim(fn (int $limit) => MqttLogger::query()->where('created_at', '<', $before)->orderBy('created_at')->limit($limit)->delete(), $deadline);
        }
    }

    /**
     * Small deletes keep the locks short.
     *
     * @param  callable(int): int  $delete  Deletes up to a number of rows and returns how many
     */
    protected function trim(callable $delete, DateTimeInterface $deadline): void
    {
        do {
            $deleted = $delete(self::CHUNK);
        } while ($deleted === self::CHUNK && now() < $deadline);
    }
}
