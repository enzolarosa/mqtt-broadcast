<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Support\MessageLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

uses(RefreshDatabase::class);

test('it stores a message in a readable form', function (string $message, mixed $stored) {
    $log = new MessageLog;
    $log->add('default', 'test/topic', $message);
    $log->flush();

    $row = MqttLogger::sole();

    expect($row->message)->toEqual($stored)
        ->and($row->broker)->toBe('default')
        ->and($row->topic)->toBe('test/topic')
        ->and($row->external_id)->not->toBeEmpty();
})->with([
    'text' => ['hello', 'hello'],
    'JSON' => ['{"temperature":21.5}', ['temperature' => 21.5]],
    'binary' => ["\x00\xff\xfe", 'base64:'.base64_encode("\x00\xff\xfe")],
]);

test('it stores messages together', function () {
    $log = new MessageLog;
    DB::enableQueryLog();

    foreach (range(1, 501) as $i) {
        $log->add('default', 'test/topic', "message {$i}");
    }

    expect(MqttLogger::count())->toBe(500);

    $log->flush();
    $log->flush();

    expect(MqttLogger::count())->toBe(501)
        ->and(collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with($query['query'], 'insert')))->toHaveCount(2);
});

test('it goes on when the messages cannot be stored', function () {
    Exceptions::fake();
    $log = new MessageLog;

    config(['mqtt-broadcast.logs.table' => 'missing']);
    $log->add('default', 'test/topic', 'lost');
    $log->flush();
    config(['mqtt-broadcast.logs.table' => 'mqtt_loggers']);

    Exceptions::assertReportedCount(1);
});
