<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config(['mqtt-broadcast.env' => 'local']);
});

test('the exit code tells the state', function (int $heartbeatAgo, bool $working, int $exitCode, string $output) {
    BrokerProcess::factory()->create([
        'connection' => 'default', 'working' => $working,
        'started_at' => now()->subHour(), 'last_heartbeat_at' => now()->subSeconds($heartbeatAgo),
    ]);

    $this->artisan('mqtt-broadcast:status')->expectsOutputToContain($output)->assertExitCode($exitCode);
})->with([
    'running' => [1, true, 0, 'is running'],
    'paused' => [1, false, 1, 'Paused: default'],
    'stopped' => [600, true, 2, 'Not running: default'],
]);

test('a record of a connection outside the environment does not count', function () {
    BrokerProcess::factory()->create(['name' => 'a', 'connection' => 'default', 'working' => true, 'started_at' => now()->subHour(), 'last_heartbeat_at' => now()]);
    BrokerProcess::factory()->create(['name' => 'b', 'connection' => 'removed', 'last_heartbeat_at' => now()->subHour()]);

    $this->artisan('mqtt-broadcast:status')->assertExitCode(0);
});

test('a connection without a supervisor is not running', function () {
    $this->artisan('mqtt-broadcast:status')->expectsOutputToContain('Not running: default')->assertExitCode(2);
});

test('pause and continue fail when nothing runs on this machine', function (string $command) {
    $this->artisan($command)->expectsOutputToContain('is not running on this machine')->assertExitCode(1);
})->with(['mqtt-broadcast:pause', 'mqtt-broadcast:continue']);

test('one connection can be paused and continued by name', function () {
    $brokers = app(BrokerRepository::class);

    $this->artisan('mqtt-broadcast:pause default')->expectsOutputToContain('Pausing [default]')->assertExitCode(0);
    expect($brokers->isConnectionPaused('default'))->toBeTrue();

    $this->artisan('mqtt-broadcast:continue default')->expectsOutputToContain('Continuing [default]')->assertExitCode(0);
    expect($brokers->isConnectionPaused('default'))->toBeFalse();

    $this->artisan('mqtt-broadcast:pause typo')->expectsOutputToContain('No supervisor listens to [typo]')->assertExitCode(1);
});
