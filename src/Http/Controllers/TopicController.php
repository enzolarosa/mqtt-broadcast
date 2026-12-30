<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Http\Controllers;

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use enzolarosa\MqttBroadcast\Repositories\TopicRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

class TopicController extends Controller
{
    public function __construct(protected TopicRepository $topics) {}

    /**
     * The followed topics with their latest message. Without the message log only its time is known.
     */
    public function followed(MessageCountRepository $counts): JsonResponse
    {
        $logging = (bool) config('mqtt-broadcast.logs.enable', false);

        return response()->json([
            'data' => $this->topics->followed()->map(function (object $followed) use ($counts, $logging) {
                $message = $logging
                    ? MqttLogger::where('broker', $followed->connection)->where('topic', $followed->topic)->latest()->latest('id')->first()
                    : null;

                return [
                    'connection' => $followed->connection,
                    'topic' => $followed->topic,
                    'message_preview' => $message ? Str::limit((string) $message->payload(), 100) : null,
                    'last_message_at' => $message?->created_at->toIso8601String() ?? $counts->lastMessage($followed->connection, $followed->topic),
                ];
            }),
        ]);
    }

    public function follow(Request $request): JsonResponse
    {
        $this->topics->follow(...$this->topic($request));

        return response()->json(status: 201);
    }

    public function unfollow(Request $request): JsonResponse
    {
        $this->topics->unfollow(...$this->topic($request));

        return response()->json(status: 204);
    }

    public function hidden(): JsonResponse
    {
        return response()->json(['data' => $this->topics->hidden()]);
    }

    public function hide(Request $request): JsonResponse
    {
        $request->validate(['filter' => ['required', 'string', 'max:255', 'regex:'.TopicRepository::FILTER]]);
        $this->topics->hide($request->string('filter')->toString());

        return response()->json(status: 201);
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate(['filter' => 'required|string']);
        $this->topics->show($request->string('filter')->toString());

        return response()->json(status: 204);
    }

    /**
     * @return array{connection: string, topic: string}
     */
    protected function topic(Request $request): array
    {
        $request->validate(['connection' => 'required|string|max:255', 'topic' => 'required|string|max:255']);

        return ['connection' => $request->string('connection')->toString(), 'topic' => $request->string('topic')->toString()];
    }
}
