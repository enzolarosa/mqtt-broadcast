<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Exceptions\RateLimitExceededException;
use enzolarosa\MqttBroadcast\Facades\MqttBroadcast;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Jobs\MqttMessageJob;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PhpMqtt\Client\MqttClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->client = Mockery::mock(MqttClient::class);
    $this->client->shouldReceive('isConnected')->andReturn(true)->byDefault();
    $this->client->shouldReceive('disconnect')->byDefault();

    $factory = Mockery::mock(MqttClientFactory::class);
    $factory->shouldReceive('create')->andReturn($this->client);
    $factory->shouldReceive('getConnectionSettings')->andReturn(['settings' => null, 'cleanSession' => true]);
    $this->app->instance(MqttClientFactory::class, $factory);
});

function failedMqttJob(array $attributes = []): FailedMqttJob
{
    return FailedMqttJob::create([
        'broker' => 'default',
        'topic' => 'test/topic',
        'message' => 'hello',
        'qos' => 0,
        'exception' => 'Connection refused',
        'failed_at' => now()->subHour(),
        ...$attributes,
    ])->fresh();
}

function limitToOneMessage(string $strategy): void
{
    config([
        'mqtt-broadcast.defaults.connection.rate_limiting.max_per_minute' => 1,
        'mqtt-broadcast.rate_limiting.strategy' => $strategy,
    ]);
}

test('a rejected message fails when publishing, an accepted one is counted once', function () {
    limitToOneMessage('reject');
    $this->client->shouldReceive('publish')->once();

    MqttBroadcast::publish('test/topic', 'first');

    expect(fn () => MqttBroadcast::publish('test/topic', 'second'))->toThrow(RateLimitExceededException::class);
});

test('a throttled message is postponed as a new job', function () {
    limitToOneMessage('throttle');
    $this->client->shouldReceive('publish')->once();
    Queue::fake();

    (new MqttMessageJob('test/topic', 'first'))->withFakeQueueInteractions()->handle();
    $second = (new MqttMessageJob('test/topic', 'second'))->withFakeQueueInteractions();
    $second->handle();

    $second->assertNotReleased();
    Queue::assertPushed(MqttMessageJob::class, 1);
    Queue::assertPushed(fn (MqttMessageJob $job) => $job->delay > 0
        && $job->job === null
        && $this->getProtectedProperty($job, 'message') === 'second');
});

test('a throttled message cannot be postponed without a queue', function () {
    limitToOneMessage('throttle');
    $this->client->shouldReceive('publish')->once();

    MqttBroadcast::publishSync('test/topic', 'first');

    expect(fn () => MqttBroadcast::publishSync('test/topic', 'second'))->toThrow(RateLimitExceededException::class);
});

test('a delivered retry removes the failed job', function () {
    $failed = failedMqttJob();
    $this->client->shouldReceive('publish')->once();

    (new MqttMessageJob('test/topic', 'hello'))->retryOf($failed->external_id)->handle();

    expect(FailedMqttJob::count())->toBe(0);
});

test('a retry of a removed failed job is not published', function () {
    $failed = failedMqttJob();
    $failed->delete();
    $this->client->shouldNotReceive('publish');

    (new MqttMessageJob('test/topic', 'hello'))->retryOf($failed->external_id)->handle();
});

test('a failed retry updates the failed job instead of adding another', function () {
    $failed = failedMqttJob(['retried_at' => now(), 'retry_count' => 1]);

    (new MqttMessageJob('test/topic', 'hello'))->retryOf($failed->external_id)->failed(new RuntimeException('Still down'));

    expect(FailedMqttJob::count())->toBe(1)
        ->and($failed->fresh()->retried_at)->toBeNull()
        ->and($failed->fresh()->retry_count)->toBe(1)
        ->and($failed->fresh()->exception)->toContain('Still down');
});

test('a delivered message is stored in the log with its full topic', function () {
    config(['mqtt-broadcast.logs.enable' => true, 'mqtt-broadcast.connections.default.prefix' => 'plant/']);
    $this->client->shouldReceive('publish')->once();

    MqttBroadcast::publishSync('test/topic', ['value' => 1]);

    $log = MqttLogger::sole();
    expect($log->topic)->toBe('plant/test/topic')
        ->and($log->message)->toBe(['value' => 1])
        ->and($log->published)->toBeTrue();
});

test('a message is not stored when the log is off or the delivery fails', function () {
    config(['mqtt-broadcast.logs.enable' => false]);
    $this->client->shouldReceive('publish')->once();
    MqttBroadcast::publishSync('test/topic', 'hello');

    config(['mqtt-broadcast.logs.enable' => true]);
    $this->client->shouldReceive('publish')->once()->andThrow(new RuntimeException('Connection lost'));
    expect(fn () => MqttBroadcast::publishSync('test/topic', 'hello'))->toThrow(RuntimeException::class);

    expect(MqttLogger::count())->toBe(0);
});
