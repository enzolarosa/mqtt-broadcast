<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Jobs\MqttMessageJob;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class FailedJobController extends Controller
{
    /**
     * List failed MQTT jobs.
     *
     * Returns paginated list ordered by most recent failure.
     * Filterable by broker and topic.
     */
    public function index(Request $request): JsonResponse
    {
        $query = FailedMqttJob::query()->orderBy('failed_at', 'desc');

        if ($broker = $request->get('broker')) {
            $query->where('broker', $broker);
        }

        if ($topic = $request->get('topic')) {
            $query->where('topic', 'like', "%{$topic}%");
        }

        $limit = max(1, min((int) $request->get('limit', 30), 100));
        $jobs = $query->limit($limit)->get();

        return response()->json([
            'data' => $jobs->map(fn ($job) => $this->formatJob($job))->values(),
            'meta' => [
                'count' => $jobs->count(),
                'total' => FailedMqttJob::count(),
                'limit' => $limit,
                'filters' => [
                    'broker' => $request->get('broker'),
                    'topic' => $request->get('topic'),
                ],
            ],
        ]);
    }

    /**
     * Get details for a specific failed job.
     */
    public function show(string $id): JsonResponse
    {
        $job = FailedMqttJob::where('external_id', $id)->firstOrFail();

        return response()->json([
            'data' => [
                ...$this->formatJob($job),
                'exception' => $job->exception,
                'message' => $job->message,
            ],
        ]);
    }

    /**
     * Retry a single failed job.
     *
     * The record stays until the message is delivered.
     */
    public function retry(string $id): JsonResponse
    {
        $job = FailedMqttJob::where('external_id', $id)->firstOrFail();

        $this->dispatchRetry($job);

        return response()->json([
            'data' => $this->formatJob($job),
        ]);
    }

    /**
     * Retry all failed jobs that are not already waiting for a retry, optionally of one broker.
     */
    public function retryAll(Request $request): JsonResponse
    {
        $retried = 0;

        $this->ofBroker($request)->whereNull('retried_at')->lazyById()->each(function (FailedMqttJob $job) use (&$retried) {
            $this->dispatchRetry($job);
            $retried++;
        });

        return response()->json([
            'data' => ['retried' => $retried],
        ]);
    }

    /**
     * Delete a single failed job.
     */
    public function destroy(string $id): JsonResponse
    {
        FailedMqttJob::where('external_id', $id)->firstOrFail()->delete();

        return response()->json(status: 204);
    }

    /**
     * Delete all failed jobs, optionally of one broker.
     */
    public function flush(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['flushed' => $this->ofBroker($request)->delete()],
        ]);
    }

    /**
     * @return Builder<FailedMqttJob>
     */
    protected function ofBroker(Request $request): Builder
    {
        return FailedMqttJob::query()
            ->when($request->input('broker'), fn (Builder $query, string $broker) => $query->where('broker', $broker));
    }

    /**
     * Queue the message again. The job deletes the record once the message is delivered.
     */
    protected function dispatchRetry(FailedMqttJob $job): void
    {
        $job->update(['retried_at' => now(), 'retry_count' => $job->retry_count + 1]);

        dispatch((new MqttMessageJob(
            topic: $job->topic,
            message: $job->message,
            broker: $job->broker,
            qos: $job->qos,
        ))->retryOf($job->external_id));
    }

    protected function formatJob(FailedMqttJob $job): array
    {
        $message = $job->message;
        $preview = is_array($message)
            ? json_encode($message, JSON_UNESCAPED_SLASHES)
            : (string) $message;

        if (mb_strlen($preview) > 100) {
            $preview = mb_strcut($preview, 0, 100).'...';
        }

        $exceptionLines = explode("\n", $job->exception);
        $exceptionPreview = $exceptionLines[0] ?? $job->exception;

        return [
            'id' => $job->external_id,
            'broker' => $job->broker,
            'topic' => $job->topic,
            'message_preview' => $preview,
            'exception_preview' => $exceptionPreview,
            'qos' => $job->qos,
            'retain' => $job->retain,
            'failed_at' => $job->failed_at->toIso8601String(),
            'failed_at_human' => $job->failed_at->diffForHumans(),
            'retried_at' => $job->retried_at?->toIso8601String(),
            'retry_count' => $job->retry_count,
        ];
    }
}
