<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Listeners\Logger;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('it stores a binary message encoded', function () {
    (new Logger)->handle(new MqttMessageReceived('test/topic', "\x00\xff\xfe"));

    expect(MqttLogger::sole()->message)->toBe('base64:'.base64_encode("\x00\xff\xfe"));
});

test('it is only queued when logging is enabled', function (bool $enabled) {
    config(['mqtt-broadcast.logs.enable' => $enabled]);

    expect((new Logger)->shouldQueue(new MqttMessageReceived('test/topic', 'hello')))->toBe($enabled);
})->with([true, false]);
