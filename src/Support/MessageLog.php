<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Support\Str;
use Throwable;

/**
 * Collects messages and stores them together, which is many times faster than one by one.
 */
class MessageLog
{
    protected const MAX_ROWS = 500;

    protected const MAX_BYTES = 1024 * 1024;

    /** @var array<int, array<string, mixed>> */
    protected array $rows = [];

    protected int $bytes = 0;

    public function add(string $connection, string $topic, string $message, bool $published = false): void
    {
        // JSON is stored as it is. Other text becomes a JSON string, encoded first when it is binary
        if (! json_validate($message)) {
            $message = json_encode(mb_check_encoding($message, 'UTF-8') ? $message : 'base64:'.base64_encode($message), JSON_THROW_ON_ERROR);
        }

        $this->rows[] = [
            'external_id' => (string) Str::uuid(),
            'broker' => $connection,
            'topic' => mb_substr($topic, 0, 255),
            'message' => $message,
            'published' => $published,
            'created_at' => $now = now()->toDateTimeString(),
            'updated_at' => $now,
        ];
        $this->bytes += mb_strlen($message, '8bit');

        if (count($this->rows) >= self::MAX_ROWS || $this->bytes >= self::MAX_BYTES) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->rows === []) {
            return;
        }

        $rows = $this->rows;
        $this->rows = [];
        $this->bytes = 0;

        try {
            MqttLogger::query()->insert($rows);
        } catch (Throwable $e) {
            // Receiving and publishing messages matters more than logging them
            report($e);
        }
    }
}
