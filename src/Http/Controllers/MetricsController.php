<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class MetricsController extends Controller
{
    public function __construct(protected MessageCountRepository $counts) {}

    /**
     * Get message throughput metrics for charting.
     *
     * - hour: the last hour by minute
     * - day: the last 24 hours by hour
     * - week: the last 7 days by day
     */
    public function throughput(Request $request): JsonResponse
    {
        $period = $request->input('period', 'hour');

        [$current, $unit, $key, $length, $label] = match ($period) {
            'day' => [now()->subDay()->startOfHour(), 'hour', 'Y-m-d H', 13, 'H:00'],
            'week' => [now()->subWeek()->startOfDay(), 'day', 'Y-m-d', 10, 'M d'],
            default => [now()->subHour()->startOfMinute(), 'minute', 'Y-m-d H:i', 16, 'H:i'],
        };

        $totals = $this->counts->totals($current, $length);
        $data = [];

        while ($current <= now()) {
            $data[] = [
                'time' => $current->format($label),
                'timestamp' => $current->toIso8601String(),
                'count' => $totals->get($current->format($key), 0),
            ];

            $current = $current->copy()->add($unit, 1);
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'logging_enabled' => (bool) config('mqtt-broadcast.logs.enable', false),
                'period' => $period,
                'data_points' => count($data),
            ],
        ]);
    }

    /**
     * Get the totals and averages of the last hour, day and week, and the busiest minute of the last hour.
     */
    public function summary(): JsonResponse
    {
        $minutes = $this->counts->totals(now()->subHour(), 16);
        $lastHour = $minutes->sum();
        $last24h = $this->counts->perConnection(now()->subDay())->sum();
        $last7days = $this->counts->perConnection(now()->subWeek())->sum();
        $peak = $minutes->max() ?? 0;

        return response()->json([
            'data' => [
                'last_hour' => [
                    'total' => $lastHour,
                    'per_minute' => round($lastHour / 60, 2),
                ],
                'last_24h' => [
                    'total' => $last24h,
                    'per_hour' => round($last24h / 24, 2),
                ],
                'last_7days' => [
                    'total' => $last7days,
                    'per_day' => round($last7days / 7, 2),
                ],
                'peak_minute' => [
                    'time' => $peak > 0 ? $minutes->search($peak).':00' : null,
                    'count' => $peak,
                ],
            ],
        ]);
    }
}
