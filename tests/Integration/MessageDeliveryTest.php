<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Facades\MqttBroadcast;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Supervisors\BrokerSupervisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->requiresBroker();

    $this->received = [];
    Event::listen(MqttMessageReceived::class, function (MqttMessageReceived $event) {
        $this->received[] = $event->message;
    });

    $this->setMqttConfig('default', [
        'host' => env('MQTT_BROKER_HOST', '127.0.0.1'),
        'port' => (int) env('MQTT_BROKER_PORT', 1883),
        'prefix' => 'delivery-'.Str::random(8).'/',
        'clientId' => 'delivery-'.Str::random(8),
        'clean_session' => false,
        'qos' => 2,
    ]);

    $this->supervisor = fn () => new BrokerSupervisor(
        brokerName: 'test-'.Str::random(4),
        connection: 'default',
        repository: app(BrokerRepository::class),
        clientFactory: app(MqttClientFactory::class),
        output: null,
    );
});

function monitorUntilReceived(object $test, BrokerSupervisor $supervisor, int $count): void
{
    $deadline = microtime(true) + 5;

    while (count($test->received) < $count && microtime(true) < $deadline) {
        $supervisor->monitor();
        usleep(10_000);
    }
}

test('it delivers every message once', function (int $qos, string $message) {
    $supervisor = ($this->supervisor)();
    $supervisor->monitor();

    MqttBroadcast::publishSync('test', $message, 'default', $qos);
    monitorUntilReceived($this, $supervisor, 1);
    $supervisor->monitor();
    $supervisor->terminate();

    expect(count($this->received))->toBe(1)
        ->and($this->received[0] === $message)->toBeTrue();
})->with([0, 1, 2])->with([
    'text' => 'hello',
    '1.5 MB' => str_repeat('x', 1_500_000),
]);

test('it receives a binary message', function () {
    $supervisor = ($this->supervisor)();
    $supervisor->monitor();

    $publisher = app(MqttClientFactory::class)->create('default', 'publisher-'.Str::random(8));
    $publisher->connect();
    $publisher->publish(MqttBroadcast::getTopic('test'), "\x00\xff\xfe");
    $publisher->disconnect();
    monitorUntilReceived($this, $supervisor, 1);
    $supervisor->terminate();

    expect($this->received === ["\x00\xff\xfe"])->toBeTrue()
        ->and(MqttLogger::sole()->message)->toBe('base64:'.base64_encode("\x00\xff\xfe"));
});

test('it receives the messages sent while it was offline', function () {
    $supervisor = ($this->supervisor)();
    $supervisor->monitor();
    $supervisor->terminate();

    foreach (range(1, 20) as $number) {
        MqttBroadcast::publishSync('test', "message {$number}");
    }

    $supervisor = ($this->supervisor)();
    monitorUntilReceived($this, $supervisor, 20);
    $supervisor->terminate();

    expect($this->received)->toHaveCount(20);
});
