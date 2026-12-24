<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Jobs\MqttMessageJob;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->app['env'] = 'local';
    config(['session.driver' => 'array']);
    $this->withSession(['_token' => 'token'])->withHeader('X-CSRF-TOKEN', 'token');
    Queue::fake();

    foreach (['waiting' => now(), 'failed' => null] as $topic => $retriedAt) {
        FailedMqttJob::create([
            'broker' => 'default',
            'topic' => $topic,
            'message' => 'hello',
            'exception' => 'Connection refused',
            'failed_at' => now(),
            'retried_at' => $retriedAt,
        ]);
    }
});

test('retry keeps the failed job until the message is delivered', function () {
    $failed = FailedMqttJob::firstWhere('topic', 'failed');

    $this->post("/mqtt-broadcast/api/failed-jobs/{$failed->external_id}/retry")
        ->assertOk()
        ->assertJsonPath('data.retry_count', 1);

    expect($failed->fresh()->retried_at)->not->toBeNull();
    Queue::assertPushed(fn (MqttMessageJob $job) => $this->getProtectedProperty($job, 'failedJobId') === $failed->external_id);
});

test('retry all and delete all can be limited to one broker', function () {
    FailedMqttJob::query()->update(['retried_at' => null]);
    FailedMqttJob::firstWhere('topic', 'waiting')->update(['broker' => 'backup']);

    $this->post('/mqtt-broadcast/api/failed-jobs/retry-all', ['broker' => 'backup'])
        ->assertJsonPath('data.retried', 1);
    $this->delete('/mqtt-broadcast/api/failed-jobs?broker=backup')
        ->assertJsonPath('data.flushed', 1);

    expect(FailedMqttJob::pluck('broker')->all())->toBe(['default']);
});

test('retry all skips the jobs that are already waiting for a retry', function () {
    $this->post('/mqtt-broadcast/api/failed-jobs/retry-all')
        ->assertOk()
        ->assertJsonPath('data.retried', 1);

    $this->post('/mqtt-broadcast/api/failed-jobs/retry-all')
        ->assertJsonPath('data.retried', 0);

    Queue::assertPushed(MqttMessageJob::class, 1);
});
