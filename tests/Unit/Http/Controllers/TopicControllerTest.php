<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->app['env'] = 'local';
    $this->travelTo('2026-01-01 12:00:30');
    config(['session.driver' => 'array', 'mqtt-broadcast.logs.enable' => true]);
    $this->withSession(['_token' => 'token'])->withHeader('X-CSRF-TOKEN', 'token');
});

test('followed topics show their latest message', function () {
    foreach (['default' => 'old', 'backup' => 'other'] as $broker => $message) {
        MqttLogger::create(['broker' => $broker, 'topic' => 'sensors/one', 'message' => $message]);
    }
    MqttLogger::create(['broker' => 'default', 'topic' => 'sensors/one', 'message' => ['value' => 2]]);

    foreach (['sensors/one', 'sensors/one', 'sensors/silent'] as $topic) {
        $this->postJson('/mqtt-broadcast/api/followed-topics', ['connection' => 'default', 'topic' => $topic])->assertStatus(201);
    }

    $this->get('/mqtt-broadcast/api/followed-topics')->assertExactJson(['data' => [
        ['connection' => 'default', 'topic' => 'sensors/one', 'message_preview' => '{"value":2}', 'last_message_at' => '2026-01-01T12:00:30+00:00'],
        ['connection' => 'default', 'topic' => 'sensors/silent', 'message_preview' => null, 'last_message_at' => null],
    ]]);

    $this->deleteJson('/mqtt-broadcast/api/followed-topics', ['connection' => 'default', 'topic' => 'sensors/one'])->assertNoContent();
    $this->get('/mqtt-broadcast/api/followed-topics')->assertJsonCount(1, 'data');
});

test('the time of the latest message is known without the message log', function () {
    config(['mqtt-broadcast.logs.enable' => false]);
    receivedMessages(20, topic: 'sensors/one');
    $this->postJson('/mqtt-broadcast/api/followed-topics', ['connection' => 'default', 'topic' => 'sensors/one']);

    $this->get('/mqtt-broadcast/api/followed-topics')
        ->assertJsonPath('data.0.message_preview', null)
        ->assertJsonPath('data.0.last_message_at', '2026-01-01T12:00:10+00:00');
});

test('hidden filters match like the broker does', function (string $filter, array $hidden) {
    $topics = ['devices', 'devices/a', 'devices/a/status', 'devices/a/b/status', 'devices/a_b/status', 'devices/a1b/status', 'devices/50%', 'status'];
    foreach ($topics as $topic) {
        MqttLogger::create(['broker' => 'default', 'topic' => $topic, 'message' => 'x']);
        receivedMessages(20, topic: $topic);
    }
    MqttLogger::create(['broker' => 'default', 'topic' => null, 'message' => 'x']);

    $this->postJson('/mqtt-broadcast/api/hidden-topics', ['filter' => $filter])->assertStatus(201);
    $this->get('/mqtt-broadcast/api/hidden-topics')->assertExactJson(['data' => [$filter]]);

    $shown = array_values(array_diff($topics, $hidden));
    expect($this->get('/mqtt-broadcast/api/messages?without_hidden=1')->json('data.*.topic'))->toEqualCanonicalizing([...$shown, null])
        ->and($this->get('/mqtt-broadcast/api/topics?without_hidden=1')->json('data.*.topic'))->toEqualCanonicalizing($shown)
        ->and($this->get('/mqtt-broadcast/api/messages')->json('data'))->toHaveCount(count($topics) + 1);

    $this->deleteJson('/mqtt-broadcast/api/hidden-topics', ['filter' => $filter])->assertNoContent();
    expect($this->get('/mqtt-broadcast/api/topics?without_hidden=1')->json('data'))->toHaveCount(count($topics));
})->with([
    'one topic' => ['devices/a', ['devices/a']],
    'one level' => ['devices/+/status', ['devices/a/status', 'devices/a_b/status', 'devices/a1b/status']],
    'all levels below' => ['devices/#', ['devices', 'devices/a', 'devices/a/status', 'devices/a/b/status', 'devices/a_b/status', 'devices/a1b/status', 'devices/50%']],
    'two levels' => ['+/+', ['devices/a', 'devices/50%']],
    'underscore' => ['devices/a_b/+', ['devices/a_b/status']],
]);

test('two hidden filters both apply, together with the other filters', function () {
    foreach (['a/1', 'b/1', 'c/1', 'c/2'] as $topic) {
        MqttLogger::create(['broker' => 'default', 'topic' => $topic, 'message' => 'x']);
    }
    foreach (['a/#', 'b/+'] as $filter) {
        $this->postJson('/mqtt-broadcast/api/hidden-topics', ['filter' => $filter]);
    }

    expect($this->get('/mqtt-broadcast/api/messages?without_hidden=1&topic=/1')->json('data.*.topic'))->toBe(['c/1']);
});

test('it rejects filters that it cannot apply', function (string $filter) {
    $this->postJson('/mqtt-broadcast/api/hidden-topics', ['filter' => $filter])->assertUnprocessable();
})->with(['', 'a/#/b', 'a#', 'a+/b', 'a/+/#']);
