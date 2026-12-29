<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Queue;
use Throwable;

class DashboardStatsController extends Controller
{
    /**
     * Get dashboard statistics.
     *
     * Returns aggregated stats for the dashboard overview:
     * - Messages per minute (last hour average)
     * - Active/total brokers count
     * - Memory usage
     * - Queue pending jobs
     * - Master supervisor status
     */
    public function index(
        BrokerRepository $brokerRepository,
        MasterSupervisorRepository $masterRepository,
        MessageCountRepository $counts
    ): JsonResponse {
        $brokers = $brokerRepository->all();
        $activeBrokers = $brokers->filter(function ($broker) {
            return $broker->last_heartbeat_at > now()->subMinutes(2);
        });

        $masterSupervisor = $masterRepository->findForBrokers($brokers);

        // Every process has its own memory limit, so the largest one counts
        if ($masterSupervisor !== null) {
            $masterSupervisor['memory_mb'] = max($masterSupervisor['memory_mb'] ?? 0, $brokers->max('memory_mb') ?? 0);
        }

        $messagesLastHour = $counts->perConnection(now()->subHour())->sum();

        // Get queue size (some drivers like 'sync' do not support size())
        $queueName = config('mqtt-broadcast.queue.name', 'default');

        try {
            $queuePending = Queue::size($queueName);
        } catch (Throwable) {
            $queuePending = 0;
        }

        // Master supervisor data
        $masterData = is_array($masterSupervisor) ? $masterSupervisor : (array) $masterSupervisor;

        return response()->json([
            'data' => [
                'status' => $activeBrokers->isNotEmpty() ? 'running' : 'stopped',

                // Brokers
                'brokers' => [
                    'total' => $brokers->count(),
                    'active' => $activeBrokers->count(),
                    'stale' => $brokers->count() - $activeBrokers->count(),
                ],

                // Messages
                'messages' => [
                    'per_minute' => round($messagesLastHour / 60, 2),
                    'last_hour' => $messagesLastHour,
                    'last_24h' => $counts->perConnection(now()->subDay())->sum(),
                    'logging_enabled' => config('mqtt-broadcast.logs.enable', false),
                ],

                // Queue
                'queue' => [
                    'pending' => $queuePending,
                    'name' => $queueName,
                ],

                // Memory
                'memory' => [
                    'current_mb' => $masterData['memory_mb'] ?? 0,
                    'threshold_mb' => config('mqtt-broadcast.memory.threshold_mb', 128),
                    'usage_percent' => $this->calculateMemoryUsagePercent($masterData),
                ],

                // Failed Jobs (DLQ)
                'failed_jobs' => [
                    'total' => FailedMqttJob::count(),
                    'pending_retry' => FailedMqttJob::whereNull('retried_at')->count(),
                ],

                // Uptime
                'uptime_seconds' => $this->calculateUptime($masterData),
            ],
        ]);
    }

    /**
     * Calculate memory usage percentage.
     */
    protected function calculateMemoryUsagePercent(array $masterData): float
    {
        $memory = $masterData['memory_mb'] ?? 0;
        $threshold = config('mqtt-broadcast.memory.threshold_mb', 128);

        if ($threshold <= 0) {
            return 0;
        }

        return round(($memory / $threshold) * 100, 1);
    }

    /**
     * Calculate uptime in seconds.
     */
    protected function calculateUptime(array $masterData): int
    {
        $startedAt = $masterData['started_at'] ?? null;

        if (! $startedAt) {
            return 0;
        }

        return (int) \Carbon\Carbon::parse($startedAt)->diffInSeconds(now(), false);
    }
}
