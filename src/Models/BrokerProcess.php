<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string $connection
 * @property int $pid
 * @property bool $working
 * @property ?Carbon $started_at
 * @property ?Carbon $last_heartbeat_at
 * @property ?float $memory_mb
 */
class BrokerProcess extends Model
{
    use HasFactory;

    /**
     * From the best to the worst state of a supervisor.
     */
    public const STATES = ['running', 'paused', 'starting', 'late', 'stopped'];

    protected $table = 'mqtt_brokers';

    protected $fillable = [
        'name',
        'connection',
        'pid',
        'started_at',
        'last_heartbeat_at',
        'memory_mb',
        'working',
    ];

    /**
     * The machine it runs on.
     */
    public function host(): string
    {
        return Str::beforeLast($this->name, '-');
    }

    /**
     * The heartbeat is the only proof that a supervisor reads from its broker.
     */
    public function state(): string
    {
        $age = $this->last_heartbeat_at?->diffInSeconds(now()) ?? PHP_INT_MAX;

        return match (true) {
            $age >= 120 => 'stopped',
            $age >= 30 => 'late',
            ! $this->working => 'paused',
            // Registering writes the first heartbeat, before the broker is reached
            $this->last_heartbeat_at <= $this->started_at => 'starting',
            default => 'running',
        };
    }

    protected function casts(): array
    {
        return [
            'name' => 'string',
            'connection' => 'string',
            'pid' => 'integer',
            'started_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'memory_mb' => 'float',
            'working' => 'boolean',
        ];
    }
}
