<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Jobs;

use DateTimeInterface;
use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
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

    public function handle(): void
    {
        $deadline = now()->addSeconds(self::TIME_LIMIT);

        BrokerProcess::query()->where('last_heartbeat_at', '<', now()->subDay())->delete();

        if ($hours = (int) config('mqtt-broadcast.trim.failed')) {
            $before = now()->subHours($hours);

            // A message that was retried recently may still wait in the queue
            $this->trim(fn () => FailedMqttJob::query()
                ->where('failed_at', '<', $before)
                ->where(fn (Builder $query) => $query->whereNull('retried_at')->orWhere('retried_at', '<', $before))
                ->orderBy('failed_at'), $deadline);
        }

        if ($hours = (int) config('mqtt-broadcast.trim.messages')) {
            $before = now()->subHours($hours);

            $this->trim(fn () => MqttLogger::query()->where('created_at', '<', $before)->orderBy('created_at'), $deadline);
        }
    }

    /**
     * Small deletes keep the locks short.
     *
     * @param  callable(): Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    protected function trim(callable $query, DateTimeInterface $deadline): void
    {
        do {
            $deleted = $query()->limit(self::CHUNK)->delete();
        } while ($deleted === self::CHUNK && now() < $deadline);
    }
}
