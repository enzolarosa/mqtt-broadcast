<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->app['env'] = 'local';
    $this->travelTo('2026-01-01 12:00:30');
    config(['session.driver' => 'array']);
    $this->withSession(['_token' => 'token'])->withHeader('X-CSRF-TOKEN', 'token');
});

function supervisor(int $startedAgo, int $heartbeatAgo, array $attributes = []): void
{
    BrokerProcess::factory()->create([
        'connection' => 'default',
        'working' => true,
        'started_at' => now()->subSeconds($startedAgo),
        'last_heartbeat_at' => now()->subSeconds($heartbeatAgo),
        ...$attributes,
    ]);
}

test('the state comes from the heartbeat', function (int $startedAgo, int $heartbeatAgo, bool $working, string $state) {
    supervisor($startedAgo, $heartbeatAgo, ['working' => $working]);

    $this->get('/mqtt-broadcast/api/connections')->assertOk()->assertJsonPath('data.0.state', $state);
})->with([
    'running' => [600, 1, true, 'running'],
    'broker not reached yet' => [5, 5, true, 'starting'],
    'paused' => [600, 1, false, 'paused'],
    'late' => [600, 45, true, 'late'],
    'stopped' => [600, 180, true, 'stopped'],
]);

test('a second running supervisor keeps the connection running', function () {
    supervisor(600, 1);
    supervisor(9000, 8000);

    $this->get('/mqtt-broadcast/api/connections')
        ->assertJsonPath('data.0.state', 'running')
        ->assertJsonPath('data.0.supervisors.1.state', 'stopped');
});

test('it lists configured connections without a supervisor', function () {
    $this->setMqttConfig('alerts', ['host' => 'alerts.test']);

    $this->get('/mqtt-broadcast/api/connections')
        ->assertJsonPath('data.0.name', 'default')
        ->assertJsonPath('data.0.state', 'not_started')
        ->assertJsonPath('data.1.name', 'alerts')
        ->assertJsonPath('data.1.state', 'publish_only');
});

test('it counts messages by minute without the message log and failures by connection', function () {
    config(['mqtt-broadcast.logs.enable' => false]);

    foreach ([20, 10, 60 * 5, 60 * 5, 60 * 90] as $age) {
        receivedMessages($age);
    }
    foreach ([null, now()] as $retriedAt) {
        FailedMqttJob::create(['broker' => 'default', 'topic' => 't', 'exception' => 'e', 'failed_at' => now(), 'retried_at' => $retriedAt]);
    }

    $connection = $this->get('/mqtt-broadcast/api/connections')->json('data.0');

    expect($connection['messages_last_minute'])->toBe(0)
        ->and($connection['messages_per_minute'])->toHaveCount(60)
        ->and($connection['messages_per_minute'][55])->toBe(2)
        ->and(array_sum($connection['messages_per_minute']))->toBe(2)
        ->and($connection['last_message_at'])->toStartWith('2026-01-01T12:00:20')
        ->and($connection['failed'])->toBe(2)
        ->and($connection['retrying'])->toBe(1);
});

test('it pauses and continues a connection', function () {
    supervisor(600, 1);
    $this->postJson('/mqtt-broadcast/api/connections/default/pause')->assertStatus(202);
    $this->travel(5)->minutes();
    $this->postJson('/mqtt-broadcast/api/connections/default/pause')->assertStatus(202);

    $this->get('/mqtt-broadcast/api/connections')->assertJsonPath('data.0.paused_at', '2026-01-01T12:00:30+00:00');

    $this->postJson('/mqtt-broadcast/api/connections/default/continue')->assertStatus(202);
    $this->get('/mqtt-broadcast/api/connections')->assertJsonPath('data.0.paused_at', null);
});

test('it does not pause a connection that nothing listens to', function () {
    $this->setMqttConfig('alerts', ['host' => 'alerts.test']);

    $this->postJson('/mqtt-broadcast/api/connections/alerts/pause')->assertNotFound();
});

test('only dashboard users can pause', function () {
    $this->app['env'] = 'production';

    $this->postJson('/mqtt-broadcast/api/connections/default/pause')->assertForbidden();

    // Rolling back the migrations asks for confirmation in production
    $this->app['env'] = 'testing';
});
