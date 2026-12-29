<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use enzolarosa\MqttBroadcast\Support\MessageCounter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function messageCounter(string $connection = 'default'): MessageCounter
{
    return new MessageCounter($connection, app(MessageCountRepository::class));
}

function countedMessages(string $topic = ''): int
{
    return (int) DB::table('mqtt_message_counts')->where('topic', $topic)->sum('messages');
}

test('processes add to the same totals', function () {
    foreach ([messageCounter(), messageCounter()] as $counter) {
        foreach (['a', 'a', '12'] as $topic) {
            $counter->add($topic);
        }

        $counter->save(force: true);
        $counter->save(force: true);
    }

    expect(countedMessages())->toBe(6)
        ->and(countedMessages('a'))->toBe(4)
        ->and(countedMessages('12'))->toBe(2)
        ->and(DB::table('mqtt_message_counts')->where('topic', 'a')->count())->toBeLessThanOrEqual(2);
});

test('it does not write on every call', function () {
    $counter = messageCounter();
    $counter->add('a');
    $counter->save();
    $counter->add('a');
    $counter->save();

    expect(countedMessages())->toBe(1)->and(countedMessages('a'))->toBe(1);

    $counter->save(force: true);

    expect(countedMessages())->toBe(2)->and(countedMessages('a'))->toBe(2);
});

test('it keeps the counts when saving fails', function () {
    $counter = messageCounter();
    $counter->add('a');

    Schema::rename('mqtt_message_counts', 'away');
    $counter->save(force: true);
    Schema::rename('away', 'mqtt_message_counts');

    $counter->add('a');
    $counter->save(force: true);

    expect(countedMessages())->toBe(2)->and(countedMessages('a'))->toBe(2);
});

test('it counts every message but limits the number of topics', function () {
    $counter = messageCounter();

    for ($i = 0; $i < 1200; $i++) {
        $counter->add("device/{$i}");
    }

    $counter->save(force: true);

    expect(countedMessages())->toBe(1200)
        ->and(DB::table('mqtt_message_counts')->where('topic', '!=', '')->distinct()->count('topic'))->toBeLessThanOrEqual(2000)->toBeGreaterThanOrEqual(1000);
});

test('topics that are longer than the column are counted together', function () {
    $counter = messageCounter();
    $counter->add(str_repeat('a', 255).'1');
    $counter->add(str_repeat('a', 255).'2');
    $counter->save(force: true);

    expect(countedMessages(str_repeat('a', 255)))->toBe(2);
});
