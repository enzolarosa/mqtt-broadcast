<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class MessageLogController extends Controller
{
    /**
     * Get recent MQTT messages.
     *
     * Returns paginated list of recent messages with filtering options:
     * - Filter by broker connection
     * - Filter by topic (partial match)
     * - Limit results (default: 30, max: 100)
     * - Order by created_at desc
     *
     * Only works if logging is enabled in config.
     */
    public function index(Request $request): JsonResponse
    {
        // Check if logging is enabled
        if (! config('mqtt-broadcast.logs.enable', false)) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'logging_enabled' => false,
                    'message' => 'Message logging is disabled. Enable it in config/mqtt-broadcast.php',
                ],
            ]);
        }

        $query = MqttLogger::query()
            ->orderBy('created_at', 'desc');

        // Filter by broker
        if ($broker = $request->get('broker')) {
            $query->where('broker', $broker);
        }

        // Filter by topic (partial match)
        if ($topic = $request->get('topic')) {
            $query->where('topic', 'like', "%{$topic}%");
        }

        // Limit results (default: 30, max: 100)
        $limit = min((int) $request->get('limit', 30), 100);

        $messages = $query->limit($limit)->get();

        return response()->json([
            'data' => $messages->map(function ($log) {
                return [
                    'id' => $log->id,
                    'broker' => $log->broker,
                    'topic' => $log->topic,
                    'message' => $this->formatMessage($log->payload()),
                    'message_preview' => $this->getMessagePreview($log->payload()),
                    'created_at' => $log->created_at->toIso8601String(),
                    'created_at_human' => $log->created_at->diffForHumans(),
                ];
            })->values(),
            'meta' => [
                'logging_enabled' => true,
                'count' => $messages->count(),
                'limit' => $limit,
                'filters' => [
                    'broker' => $request->get('broker'),
                    'topic' => $request->get('topic'),
                ],
            ],
        ]);
    }

    /**
     * Get details for a specific message.
     */
    public function show(int $id): JsonResponse
    {
        if (! config('mqtt-broadcast.logs.enable', false)) {
            return response()->json([
                'error' => 'Message logging is disabled',
            ], 404);
        }

        $log = MqttLogger::find($id);

        if (! $log) {
            return response()->json([
                'error' => 'Message not found',
            ], 404);
        }

        return response()->json([
            'data' => [
                'id' => $log->id,
                'broker' => $log->broker,
                'topic' => $log->topic,
                'message' => $log->message, // Full message
                'is_json' => $this->isJson($log->payload()),
                'message_parsed' => $this->parseMessage($log->payload()),
                'created_at' => $log->created_at->toIso8601String(),
                'created_at_human' => $log->created_at->diffForHumans(),
            ],
        ]);
    }

    /**
     * Get the topics with the most messages in the last 24 hours.
     */
    public function topics(MessageCountRepository $counts): JsonResponse
    {
        return response()->json([
            'data' => $counts->busiestTopics(now()->subDay(), 20)->map(fn (object $topic) => [
                'connection' => $topic->connection,
                'topic' => $topic->topic,
                'count' => (int) $topic->total,
            ]),
        ]);
    }

    /**
     * Format message for API response.
     */
    protected function formatMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        // Try to parse as JSON for better formatting
        if ($this->isJson($message)) {
            $decoded = json_decode($message, true);

            return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        return $message;
    }

    /**
     * Get message preview (first 100 chars).
     */
    protected function getMessagePreview(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $preview = $this->isJson($message)
            ? json_encode(json_decode($message), JSON_UNESCAPED_SLASHES)
            : $message;

        if (mb_strlen($preview) > 100) {
            return mb_strcut($preview, 0, 100).'...';
        }

        return $preview;
    }

    /**
     * Check if string is valid JSON.
     */
    protected function isJson(?string $string): bool
    {
        if ($string === null) {
            return false;
        }

        json_decode($string);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Parse message (JSON or raw).
     */
    protected function parseMessage(?string $message): mixed
    {
        if ($message === null) {
            return null;
        }

        if ($this->isJson($message)) {
            return json_decode($message, true);
        }

        return $message;
    }
}
