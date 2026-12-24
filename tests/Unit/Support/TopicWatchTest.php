<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Support\TopicWatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('it saves the last message of the topics that match a filter', function () {
    config(['mqtt-broadcast.alerts.silent.default' => ['machines/+/status' => 5, 'plant/#' => 10]]);
    $watch = new TopicWatch('default');

    foreach (['machines/1/status', 'machines/1/status', 'machines/2/status', 'plant/a/b', 'machines/1/other', 'other'] as $topic) {
        $watch->seen($topic);
    }

    $watch->save();

    expect(DB::table('mqtt_topics')->orderBy('topic')->pluck('topic')->all())->toBe(['machines/1/status', 'machines/2/status', 'plant/a/b']);
});

test('it writes at most every ten seconds, and updates the same row', function () {
    config(['mqtt-broadcast.alerts.silent.default' => ['a' => 5]]);
    DB::table('mqtt_topics')->insert(['connection' => 'default', 'topic' => 'a', 'last_message_at' => '2026-01-01 00:00:00']);
    $watch = new TopicWatch('default');

    $watch->seen('a');
    $watch->save();
    expect(DB::table('mqtt_topics')->sole()->last_message_at)->not->toBe('2026-01-01 00:00:00');

    DB::table('mqtt_topics')->delete();
    $watch->seen('a');
    $watch->save();
    expect(DB::table('mqtt_topics')->count())->toBe(0);

    $watch->save(force: true);
    expect(DB::table('mqtt_topics')->count())->toBe(1);
});
