<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ConnectionController extends Controller
{
    /**
     * From the best to the worst state of a supervisor.
     */
    protected const STATES = ['running', 'paused', 'starting', 'late', 'stopped'];

    /**
     * List the connections with their supervisors, messages and failures.
     */
    public function index(BrokerRepository $brokerRepository): JsonResponse
    {
        $logging = (bool) config('mqtt-broadcast.logs.enable', false);
        $supervisors = $brokerRepository->all()->groupBy('connection');
        $subscribed = (array) config('mqtt-broadcast.environments.'.app()->environment(), []);
        $start = now()->startOfMinute()->subHour();

        $failed = FailedMqttJob::query()
            ->selectRaw('broker, COUNT(*) as total, COUNT(retried_at) as retrying')
            ->groupBy('broker')
            ->toBase()
            ->get()
            ->keyBy('broker');

        $perMinute = $logging ? $this->messagesPerMinute($start) : collect();
        $lastMinute = $logging
            ? MqttLogger::query()->where('created_at', '>', now()->subMinute())
                ->selectRaw('broker, COUNT(*) as total')->groupBy('broker')->toBase()->pluck('total', 'broker')
            : collect();

        $names = collect($subscribed)
            ->merge($supervisors->keys())
            ->merge($failed->keys())
            ->merge(array_keys((array) config('mqtt-broadcast.connections', [])))
            ->unique();

        $data = $names->map(function (string $name) use ($logging, $supervisors, $subscribed, $start, $failed, $perMinute, $lastMinute) {
            $config = config("mqtt-broadcast.connections.{$name}");
            $processes = $supervisors->get($name, collect())->map(fn (BrokerProcess $process) => $this->formatSupervisor($process));

            return [
                'name' => $name,
                'host' => $config['host'] ?? null,
                'port' => isset($config['port']) ? (int) $config['port'] : null,
                'tls' => (bool) ($config['use_tls'] ?? config('mqtt-broadcast.defaults.connection.use_tls', false)),
                'state' => $this->state($processes, in_array($name, $subscribed, true)),
                'supervisors' => $processes->values(),
                'last_message_at' => $logging ? $this->lastMessageAt($name) : null,
                'messages_last_minute' => $logging ? (int) $lastMinute->get($name, 0) : null,
                'messages_per_minute' => $logging ? $this->fillMinutes($start, $perMinute->get($name, collect())) : null,
                'failed' => (int) ($failed->get($name)->total ?? 0),
                'retrying' => (int) ($failed->get($name)->retrying ?? 0),
            ];
        });

        return response()->json([
            'data' => $data->values(),
            'meta' => [
                'logging_enabled' => $logging,
                'start' => $start->toIso8601String(),
                'now' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array{name: string, pid: int, state: string, started_at: ?string, last_heartbeat_at: ?string}
     */
    protected function formatSupervisor(BrokerProcess $process): array
    {
        return [
            'name' => $process->name,
            'pid' => $process->pid,
            'state' => $this->supervisorState($process),
            'started_at' => $process->started_at?->toIso8601String(),
            'last_heartbeat_at' => $process->last_heartbeat_at?->toIso8601String(),
        ];
    }

    /**
     * The heartbeat is the only proof that a supervisor reads from its broker.
     */
    protected function supervisorState(BrokerProcess $process): string
    {
        $age = $process->last_heartbeat_at?->diffInSeconds(now()) ?? PHP_INT_MAX;

        return match (true) {
            $age >= 120 => 'stopped',
            $age >= 30 => 'late',
            ! $process->working => 'paused',
            // Registering writes the first heartbeat, before the broker is reached
            $process->last_heartbeat_at <= $process->started_at => 'starting',
            default => 'running',
        };
    }

    /**
     * @param  Collection<int, array{name: string, pid: int, state: string, started_at: ?string, last_heartbeat_at: ?string}>  $supervisors
     */
    protected function state(Collection $supervisors, bool $subscribed): string
    {
        if ($supervisors->isEmpty()) {
            return $subscribed ? 'not_started' : 'publish_only';
        }

        return collect(self::STATES)->firstOrFail(fn (string $state) => $supervisors->contains('state', $state));
    }

    protected function lastMessageAt(string $connection): ?string
    {
        $createdAt = MqttLogger::query()->where('broker', $connection)->max('created_at');

        return $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null;
    }

    /**
     * Count the messages of each connection by minute.
     *
     * @return Collection<array-key, Collection<array-key, mixed>>
     */
    protected function messagesPerMinute(Carbon $start): Collection
    {
        // Date functions differ between databases, cutting the text off after the minutes works on all
        $minute = 'SUBSTR(CAST(created_at AS CHAR(19)), 1, 16)';

        return MqttLogger::query()
            ->selectRaw("broker, {$minute} as minute, COUNT(*) as total")
            ->where('created_at', '>=', $start)
            ->groupByRaw("broker, {$minute}")
            ->toBase()
            ->get()
            ->groupBy('broker')
            ->map(fn (Collection $rows) => $rows->pluck('total', 'minute'));
    }

    /**
     * @param  Collection<array-key, mixed>  $totals
     * @return array<int, int> The last 60 complete minutes
     */
    protected function fillMinutes(Carbon $start, Collection $totals): array
    {
        return array_map(
            fn (int $minute) => (int) $totals->get($start->copy()->addMinutes($minute)->format('Y-m-d H:i'), 0),
            range(0, 59)
        );
    }
}
