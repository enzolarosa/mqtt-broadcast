<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Support\MessageLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->app['env'] = 'local';
});

test('messages endpoint returns empty when logging disabled', function () {
    config(['mqtt-broadcast.logs.enable' => false]);

    $response = $this->get('/mqtt-broadcast/api/messages');

    $response->assertStatus(200)
        ->assertJson([
            'data' => [],
            'meta' => [
                'logging_enabled' => false,
            ],
        ]);
});

test('messages endpoint returns recent messages when logging enabled', function () {
    config(['mqtt-broadcast.logs.enable' => true]);

    MqttLogger::create([
        'broker' => 'default',
        'topic' => 'sensors/temperature',
        'message' => '{"temp": 22.5}',
        'created_at' => now()->subMinutes(5),
    ]);

    MqttLogger::create([
        'broker' => 'default',
        'topic' => 'sensors/humidity',
        'message' => '{"humidity": 65}',
        'created_at' => now()->subMinutes(2),
    ]);

    $response = $this->get('/mqtt-broadcast/api/messages');

    $response->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'broker',
                    'topic',
                    'message',
                    'message_preview',
                    'created_at',
                    'created_at_human',
                ],
            ],
            'meta' => [
                'logging_enabled',
                'count',
                'limit',
            ],
        ]);
});

test('messages endpoint filters by broker', function () {
    config(['mqtt-broadcast.logs.enable' => true]);

    MqttLogger::create([
        'broker' => 'broker1',
        'topic' => 'test/topic',
        'message' => 'message 1',
        'created_at' => now(),
    ]);

    MqttLogger::create([
        'broker' => 'broker2',
        'topic' => 'test/topic',
        'message' => 'message 2',
        'created_at' => now(),
    ]);

    $response = $this->get('/mqtt-broadcast/api/messages?broker=broker1');

    $response->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJson([
            'data' => [
                ['broker' => 'broker1'],
            ],
        ]);
});

test('messages endpoint filters by topic', function () {
    config(['mqtt-broadcast.logs.enable' => true]);

    MqttLogger::create([
        'broker' => 'default',
        'topic' => 'sensors/temperature',
        'message' => 'temp data',
        'created_at' => now(),
    ]);

    MqttLogger::create([
        'broker' => 'default',
        'topic' => 'sensors/humidity',
        'message' => 'humidity data',
        'created_at' => now(),
    ]);

    $response = $this->get('/mqtt-broadcast/api/messages?topic=temperature');

    $response->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJson([
            'data' => [
                ['topic' => 'sensors/temperature'],
            ],
        ]);
});

test('messages endpoint respects limit parameter', function () {
    config(['mqtt-broadcast.logs.enable' => true]);

    // Create 50 messages
    for ($i = 0; $i < 50; $i++) {
        MqttLogger::create([
            'broker' => 'default',
            'topic' => 'test/topic',
            'message' => "message {$i}",
            'created_at' => now()->subMinutes($i),
        ]);
    }

    // Default limit is 30
    $response = $this->get('/mqtt-broadcast/api/messages');
    $response->assertStatus(200)->assertJsonCount(30, 'data');

    // Custom limit
    $response = $this->get('/mqtt-broadcast/api/messages?limit=10');
    $response->assertStatus(200)->assertJsonCount(10, 'data');

    // Max limit is 100
    $response = $this->get('/mqtt-broadcast/api/messages?limit=200');
    $response->assertStatus(200)->assertJsonCount(50, 'data'); // Only 50 exist
});

test('message show returns individual message details', function () {
    config(['mqtt-broadcast.logs.enable' => true]);

    $message = MqttLogger::create([
        'broker' => 'default',
        'topic' => 'test/topic',
        'message' => '{"test": "data", "value": 123}',
        'created_at' => now(),
    ]);

    $response = $this->get("/mqtt-broadcast/api/messages/{$message->id}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'id',
                'broker',
                'topic',
                'message',
                'is_json',
                'message_parsed',
                'created_at',
                'created_at_human',
            ],
        ])
        ->assertJson([
            'data' => [
                'is_json' => true,
                'message_parsed' => [
                    'test' => 'data',
                    'value' => 123,
                ],
            ],
        ]);
});

test('topics endpoint returns active topics with counts', function () {
    receivedMessages(0, 1, topic: 'sensors/humidity');
    receivedMessages(3600, 1, topic: 'sensors/temperature');
    receivedMessages(0, 1, topic: 'sensors/temperature');
    receivedMessages(0, 9);
    receivedMessages(3600 * 30, 9, topic: 'yesterday');

    $response = $this->get('/mqtt-broadcast/api/topics');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'topic',
                    'count',
                ],
            ],
        ]);

    $topics = $response->json('data');

    // Should be ordered by count desc
    expect($topics[0]['topic'])->toBe('sensors/temperature');
    expect($topics[0]['count'])->toBe(2);
    expect($topics[1]['topic'])->toBe('sensors/humidity');
    expect($topics[1]['count'])->toBe(1);
    expect($topics)->toHaveCount(2);
});

test('received payloads of any type can be listed and shown', function (string $payload, string $message, bool $isJson) {
    $log = new MessageLog;
    $log->add('default', 'sensors/1', $payload);
    $log->flush();

    $this->getJson('/mqtt-broadcast/api/messages')
        ->assertOk()
        ->assertJsonPath('data.0.message', $message);

    $this->getJson('/mqtt-broadcast/api/messages/'.MqttLogger::sole()->id)
        ->assertOk()
        ->assertJsonPath('data.is_json', $isJson);

    $broker = BrokerProcess::create(['name' => 'host-ab12', 'connection' => 'default', 'pid' => 1, 'working' => true]);
    $this->getJson("/mqtt-broadcast/api/brokers/{$broker->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.recent_messages');
})->with([
    'object' => ['{"temp":1}', "{\n    \"temp\": 1\n}", true],
    'number' => ['42', '42', true],
    'zero' => ['0', '0', true],
    'text' => ['hello', 'hello', false],
    'long multibyte text' => ['a'.str_repeat('è', 100), 'a'.str_repeat('è', 100), false],
]);

test('older messages are on the next page, also while new ones arrive', function () {
    config(['mqtt-broadcast.logs.enable' => true]);
    $log = new MessageLog;
    foreach (range(1, 5) as $i) {
        $log->add('default', "topic/{$i}", 'x');
    }
    $log->flush();

    $first = $this->getJson('/mqtt-broadcast/api/messages?limit=2')->assertOk();
    $log->add('default', 'topic/6', 'x');
    $log->flush();
    $second = $this->getJson('/mqtt-broadcast/api/messages?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk();
    $third = $this->getJson('/mqtt-broadcast/api/messages?limit=2&cursor='.$second->json('meta.next_cursor'))->assertOk();

    expect($first->json('data.*.topic'))->toBe(['topic/5', 'topic/4'])
        ->and($second->json('data.*.topic'))->toBe(['topic/3', 'topic/2'])
        ->and($third->json('data.*.topic'))->toBe(['topic/1'])
        ->and($third->json('meta.next_cursor'))->toBeNull();
});

test('messages endpoint filters by time in any timezone', function () {
    config(['mqtt-broadcast.logs.enable' => true, 'app.timezone' => 'Europe/Rome']);
    foreach (['09:59:59', '10:00:00', '11:00:00', '11:00:01'] as $time) {
        MqttLogger::forceCreate(['broker' => 'default', 'topic' => $time, 'message' => 'x', 'created_at' => "2026-12-30 {$time}"]);
    }

    $this->getJson('/mqtt-broadcast/api/messages?from=2026-12-30T09:00:00Z&to=2026-12-30T10:00:00Z')
        ->assertOk()
        ->assertJsonPath('data.*.topic', ['11:00:00', '10:00:00']);
});

test('messages endpoint filters by direction', function () {
    config(['mqtt-broadcast.logs.enable' => true]);
    $log = new MessageLog;
    $log->add('default', 'in', 'x');
    $log->add('default', 'out', 'x', published: true);
    $log->flush();

    $this->getJson('/mqtt-broadcast/api/messages')->assertJsonCount(2, 'data');
    $this->getJson('/mqtt-broadcast/api/messages?direction=received')->assertJsonPath('data.*.topic', ['in']);
    $this->getJson('/mqtt-broadcast/api/messages?direction=published')
        ->assertJsonPath('data.*.topic', ['out'])
        ->assertJsonPath('data.0.direction', 'published');
});

test('messages endpoint rejects wrong filters', function (string $query) {
    config(['mqtt-broadcast.logs.enable' => true]);

    $this->getJson("/mqtt-broadcast/api/messages?{$query}")->assertUnprocessable();
})->with(['from=yesterdayish', 'to=99', 'direction=sideways']);
