<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ConnectionController extends Controller
{
    /**
     * List the connections with their supervisors, messages and failures.
     */
    public function index(BrokerRepository $brokerRepository, MessageCountRepository $counts): JsonResponse
    {
        $supervisors = $brokerRepository->all()->groupBy('connection');
        $states = $brokerRepository->connectionStates();
        $start = now()->startOfMinute()->subHour();

        $failed = FailedMqttJob::query()
            ->selectRaw('broker, COUNT(*) as total, COUNT(retried_at) as retrying')
            ->groupBy('broker')
            ->toBase()
            ->get()
            ->keyBy('broker');

        $perMinute = $counts->perMinute($start);
        $lastMessages = $counts->lastMessages();
        $paused = $brokerRepository->pausedConnections();

        $names = $states->keys()
            ->merge($failed->keys())
            ->merge(array_keys((array) config('mqtt-broadcast.connections', [])))
            ->unique();

        $data = $names->map(function (string $name) use ($supervisors, $states, $start, $failed, $perMinute, $lastMessages, $paused) {
            $config = config("mqtt-broadcast.connections.{$name}");
            $minutes = $this->fillMinutes($start, $perMinute->get($name, collect()));
            $processes = $supervisors->get($name, collect())->map(fn (BrokerProcess $process) => $this->formatSupervisor($process));

            return [
                'name' => $name,
                'host' => $config['host'] ?? null,
                'port' => isset($config['port']) ? (int) $config['port'] : null,
                'tls' => (bool) ($config['use_tls'] ?? config('mqtt-broadcast.defaults.connection.use_tls', false)),
                'state' => $states->get($name, 'publish_only'),
                'paused_at' => $paused->has($name) ? Carbon::parse($paused->get($name))->toIso8601String() : null,
                'supervisors' => $processes->values(),
                'last_message_at' => $lastMessages->get($name),
                'messages_last_minute' => $minutes[59],
                'messages_per_minute' => $minutes,
                'failed' => (int) ($failed->get($name)->total ?? 0),
                'retrying' => (int) ($failed->get($name)->retrying ?? 0),
            ];
        });

        return response()->json([
            'data' => $data->values(),
            'meta' => [
                'logging_enabled' => (bool) config('mqtt-broadcast.logs.enable', false),
                'start' => $start->toIso8601String(),
                'now' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Pause a connection on every server.
     */
    public function pause(string $name, BrokerRepository $brokerRepository): JsonResponse
    {
        abort_unless($brokerRepository->connectionStates()->has($name), 404);
        $brokerRepository->pauseConnection($name);

        return response()->json(status: 202);
    }

    public function continue(string $name, BrokerRepository $brokerRepository): JsonResponse
    {
        $brokerRepository->continueConnection($name);

        return response()->json(status: 202);
    }

    /**
     * @return array{name: string, host: string, pid: int, state: string, memory_mb: ?float, started_at: ?string, last_heartbeat_at: ?string}
     */
    protected function formatSupervisor(BrokerProcess $process): array
    {
        return [
            'name' => $process->name,
            'host' => $process->host(),
            'pid' => $process->pid,
            'state' => $process->state(),
            'memory_mb' => $process->memory_mb,
            'started_at' => $process->started_at?->toIso8601String(),
            'last_heartbeat_at' => $process->last_heartbeat_at?->toIso8601String(),
        ];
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
