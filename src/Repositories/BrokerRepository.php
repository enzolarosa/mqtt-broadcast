<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Repositories;

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Repository for broker persistence operations.
 *
 * Handles CRUD operations for MQTT broker records in the database.
 * Inspired by Laravel Horizon's repository pattern.
 *
 * @see BrokerProcess
 */
class BrokerRepository
{
    /**
     * The state of every connection that this environment listens to or that has a supervisor.
     *
     * @return Collection<string, string>
     */
    public function connectionStates(): Collection
    {
        $supervisors = $this->all()->groupBy('connection');

        return collect($this->subscribedConnections())
            ->merge($supervisors->keys())
            ->unique()
            ->mapWithKeys(function (string $connection) use ($supervisors) {
                $states = $supervisors->get($connection, collect())->map(fn (BrokerProcess $process) => $process->state());

                return [$connection => collect(BrokerProcess::STATES)->first(fn (string $state) => $states->contains($state), 'not_started')];
            });
    }

    /**
     * Delete the records of processes on this machine that were killed.
     */
    public function deleteKilled(): void
    {
        $this->all()
            ->filter(fn (BrokerProcess $process) => $process->host() === ProcessIdentifier::hostname() && ! ProcessIdentifier::isSupervisor($process->pid))
            ->each(fn (BrokerProcess $process) => $this->delete($process->name));
    }

    /**
     * The connections that should receive messages but have no supervisor with a heartbeat.
     *
     * @return Collection<int, string>
     */
    public function downConnections(): Collection
    {
        $states = $this->connectionStates();
        $subscribed = $this->subscribedConnections();

        // Old records of a connection that was removed from the environment do not count
        return ($subscribed ? $states->only($subscribed) : $states)
            ->filter(fn (string $state) => in_array($state, ['stopped', 'not_started'], true))
            ->keys();
    }

    /**
     * @return array<int, string>
     */
    public function subscribedConnections(): array
    {
        $environment = config('mqtt-broadcast.env') ?? app()->environment();

        return (array) config("mqtt-broadcast.environments.{$environment}", []);
    }

    /**
     * Pause a connection on every server, until it is continued.
     */
    public function pauseConnection(string $connection): void
    {
        DB::table('mqtt_paused_connections')->insertOrIgnore(['connection' => $connection, 'paused_at' => now()]);
    }

    public function continueConnection(string $connection): void
    {
        DB::table('mqtt_paused_connections')->where('connection', $connection)->delete();
    }

    public function isConnectionPaused(string $connection): bool
    {
        return DB::table('mqtt_paused_connections')->where('connection', $connection)->exists();
    }

    /**
     * @return Collection<string, string> The time of the pause by connection
     */
    public function pausedConnections(): Collection
    {
        return DB::table('mqtt_paused_connections')->pluck('paused_at', 'connection');
    }

    /**
     * Save whether a supervisor is paused. A paused supervisor still has a heartbeat.
     * One that goes on starts to listen again.
     */
    public function setWorking(string $name, bool $working): void
    {
        BrokerProcess::where('name', $name)
            ->update([
                'working' => $working,
                'last_heartbeat_at' => now(),
                ...($working ? ['started_at' => now()] : []),
            ]);
    }

    /**
     * Create a new broker record.
     *
     * @param  string  $name  Unique broker identifier
     * @param  string  $connection  MQTT connection name
     * @return BrokerProcess The created broker instance
     */
    public function create(string $name, string $connection): BrokerProcess
    {
        return BrokerProcess::create([
            'name' => $name,
            'connection' => $connection,
            'pid' => getmypid(),
            'started_at' => now(),
            'last_heartbeat_at' => now(),
            'working' => true,
        ]);
    }

    /**
     * Find a broker by name.
     *
     * @param  string  $name  Broker name to search for
     * @return BrokerProcess|null The broker instance or null if not found
     */
    public function find(string $name): ?BrokerProcess
    {
        return BrokerProcess::where('name', $name)->first();
    }

    /**
     * Get all brokers.
     *
     * @return Collection<int, BrokerProcess> Collection of all broker instances
     */
    public function all(): Collection
    {
        return BrokerProcess::all();
    }

    /**
     * Update broker heartbeat timestamp.
     *
     * Updates the last_heartbeat_at field to indicate the broker is still alive.
     * Used for health monitoring and stale process detection.
     * Silent fail if broker doesn't exist (Horizon pattern).
     *
     * @param  string  $name  Broker name
     */
    public function touch(string $name, ?float $memoryMb = null): void
    {
        BrokerProcess::where('name', $name)
            ->update(['last_heartbeat_at' => now(), 'memory_mb' => $memoryMb]);
    }

    /**
     * Delete broker record by name.
     *
     * Silent fail if broker doesn't exist (Horizon pattern).
     *
     * @param  string  $name  Broker name to delete
     */
    public function delete(string $name): void
    {
        BrokerProcess::where('name', $name)->delete();
    }

    /**
     * Delete broker record by process ID.
     *
     * Useful for cleanup when terminating by PID.
     * May delete multiple records if multiple brokers share the same PID (edge case).
     * Silent fail if no broker with that PID exists (Horizon pattern).
     *
     * @param  int  $pid  Process ID to delete
     */
    public function deleteByPid(int $pid): void
    {
        BrokerProcess::where('pid', $pid)->delete();
    }

    /**
     * Generate a unique broker name.
     *
     * Format: {hostname-slug}-{random-token}
     * Example: "johns-macbook-a3f2"
     *
     * Maintains compatibility with existing BrokerProcess::name() logic.
     *
     * @return string Generated broker name
     */
    public function generateName(): string
    {
        $hostname = Str::slug(gethostname());
        $token = Str::lower(Str::random(4));

        return "{$hostname}-{$token}";
    }
}
