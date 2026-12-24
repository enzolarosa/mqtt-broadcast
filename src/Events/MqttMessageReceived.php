<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Events;

use Illuminate\Foundation\Events\Dispatchable;

class MqttMessageReceived
{
    use Dispatchable;

    public function __construct(
        public readonly string $topic,
        public readonly string $message,
        public readonly string $broker = 'local',
        public readonly ?int $pid = null) {}

    /**
     * Queue payloads are JSON, which cannot hold binary messages.
     *
     * @return array{topic: string, message: string, broker: string, pid: int|null}
     */
    public function __serialize(): array
    {
        return [
            'topic' => $this->topic,
            'message' => base64_encode($this->message),
            'broker' => $this->broker,
            'pid' => $this->pid,
        ];
    }

    /**
     * @param  array{topic: string, message: string, broker: string, pid: int|null}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->topic = $data['topic'];
        $this->message = base64_decode($data['message']);
        $this->broker = $data['broker'];
        $this->pid = $data['pid'];
    }

    public function getTopic(): string
    {
        return $this->topic;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getBroker(): string
    {
        return $this->broker;
    }

    public function getPid(): ?int
    {
        return $this->pid;
    }
}
