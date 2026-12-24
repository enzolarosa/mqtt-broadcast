<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Listeners\MqttListener;

function recordingListener(string $broker = 'default', string $topic = '*'): MqttListener
{
    return new class($broker, $topic) extends MqttListener
    {
        public array $received = [];

        public function __construct(string $broker, string $topic)
        {
            $this->handleBroker = $broker;
            $this->topic = $topic;
        }

        public function processMessage(string $topic, object $obj): void
        {
            $this->received[] = $topic;
        }
    };
}

test('a catch-all listener receives messages when the connection has a prefix', function () {
    config(['mqtt-broadcast.connections.default.prefix' => 'app/']);
    $listener = recordingListener();

    $listener->handle(new MqttMessageReceived('app/sensors/1', '{"temp":1}', 'default'));

    expect($listener->received)->toBe(['app/sensors/1']);
});

test('a listener only receives its own topic and connection', function () {
    config(['mqtt-broadcast.connections.default.prefix' => 'app/']);
    $listener = recordingListener(topic: 'sensors/1');

    $listener->handle(new MqttMessageReceived('app/sensors/1', '{}', 'default'));
    $listener->handle(new MqttMessageReceived('app/sensors/2', '{}', 'default'));
    $listener->handle(new MqttMessageReceived('app/sensors/1', '{}', 'other'));

    expect($listener->received)->toBe(['app/sensors/1']);
});

test('a config from an older version without a listener queue uses the default queue', function () {
    config(['mqtt-broadcast.queue' => ['name' => null]]);

    expect(recordingListener()->viaQueue())->toBe('default');
});
