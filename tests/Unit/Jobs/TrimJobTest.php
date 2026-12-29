<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Jobs\TrimJob;
use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function loggedMessage(int $hoursAgo): void
{
    MqttLogger::forceCreate(['broker' => 'default', 'topic' => "h$hoursAgo", 'message' => 'm', 'created_at' => now()->subHours($hoursAgo)]);
}

function failedMessage(string $topic, int $failedHoursAgo, ?int $retriedHoursAgo = null): void
{
    FailedMqttJob::create([
        'broker' => 'default', 'topic' => $topic, 'exception' => 'e',
        'failed_at' => now()->subHours($failedHoursAgo),
        'retried_at' => $retriedHoursAgo === null ? null : now()->subHours($retriedHoursAgo),
    ]);
}

test('it deletes messages older than a day and failures older than a week by default', function () {
    loggedMessage(23);
    loggedMessage(25);
    failedMessage('recent', 160);
    failedMessage('old', 170);

    TrimJob::dispatchSync();

    expect(MqttLogger::pluck('topic')->all())->toBe(['h23'])
        ->and(FailedMqttJob::pluck('topic')->all())->toBe(['recent']);
});

test('the periods are configurable and zero keeps everything', function () {
    config(['mqtt-broadcast.trim' => ['messages' => '2', 'failed' => 0]]);
    loggedMessage(1);
    loggedMessage(3);
    failedMessage('old', 9000);

    TrimJob::dispatchSync();

    expect(MqttLogger::pluck('topic')->all())->toBe(['h1'])
        ->and(FailedMqttJob::count())->toBe(1);
});

test('it keeps an old failure whose retry may still be queued', function () {
    failedMessage('retried now', 200, 0);
    failedMessage('retried long ago', 200, 190);

    TrimJob::dispatchSync();

    expect(FailedMqttJob::pluck('topic')->all())->toBe(['retried now']);
});

test('it removes supervisors without a heartbeat for a day', function () {
    BrokerProcess::factory()->create(['name' => 'dead', 'last_heartbeat_at' => now()->subHours(25)]);
    BrokerProcess::factory()->create(['name' => 'stopped', 'last_heartbeat_at' => now()->subHour()]);

    TrimJob::dispatchSync();

    expect(BrokerProcess::pluck('name')->all())->toBe(['stopped']);
});

test('it removes old message counts, also with a config from before they existed', function () {
    config(['mqtt-broadcast.trim' => ['messages' => 24, 'failed' => 168]]);
    receivedMessages(3600 * 24 * 7);
    receivedMessages(3600 * 24 * 9);

    TrimJob::dispatchSync();
    expect(DB::table('mqtt_message_counts')->count())->toBe(1);

    config(['mqtt-broadcast.trim.counts' => 0]);
    receivedMessages(3600 * 24 * 90);

    TrimJob::dispatchSync();
    expect(DB::table('mqtt_message_counts')->count())->toBe(2);
});
