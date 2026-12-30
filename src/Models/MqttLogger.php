<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Models;

use enzolarosa\MqttBroadcast\Models\Concerns\HasExternalId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $created_at
 * @property bool $published Sent by this application, instead of received
 */
class MqttLogger extends Model
{
    use HasExternalId;
    use HasFactory;

    protected $fillable = [
        'broker',
        'topic',
        'message',
        'published',
    ];

    protected $casts = [
        'message' => 'json',
        'published' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * The payload as text: the json cast turns JSON payloads into arrays and numbers.
     */
    public function payload(): ?string
    {
        return is_string($this->message) || $this->message === null
            ? $this->message
            : json_encode($this->message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function getConnectionName(): ?string
    {
        return config('mqtt-broadcast.logs.connection')
            ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return config('mqtt-broadcast.logs.table', 'mqtt_loggers');
    }
}
