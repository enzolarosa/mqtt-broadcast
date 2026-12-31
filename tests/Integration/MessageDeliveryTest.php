<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Facades\MqttBroadcast;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Supervisors\BrokerSupervisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        ->and(MqttLogger::where('published', false)->sole()->message)->toBe('base64:'.base64_encode("\x00\xff\xfe"));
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

test('two processes share the messages, and every message is logged', function () {
    config([
        'mqtt-broadcast.connections.default.processes' => 2,
        'mqtt-broadcast.logs.enable' => true,
    ]);
    $first = ($this->supervisor)();
    $second = ($this->supervisor)();
    $first->monitor();
    $second->monitor();

    foreach (range(1, 20) as $number) {
        MqttBroadcast::publishSync('test', "message {$number}");
    }

    monitorUntilReceived($this, $first, 10);
    $byFirst = count($this->received);
    monitorUntilReceived($this, $second, 20);
    $first->terminate();
    $second->terminate();

    expect($this->received)->toHaveCount(20)
        ->and(array_unique($this->received))->toHaveCount(20)
        ->and($byFirst)->toBeGreaterThan(0)->toBeLessThan(20)
        ->and(MqttLogger::where('published', false)->count())->toBe(20);
});

test('it stops on a signal, after the received messages are stored', function () {
    config(['mqtt-broadcast.logs.enable' => true]);
    Event::listen(MqttMessageReceived::class, fn () => posix_kill(getmypid(), SIGTERM));

    // The broker keeps this message for the session of the supervisor
    ($supervisor = ($this->supervisor)())->monitor();
    $supervisor->terminate();
    MqttBroadcast::publishSync('test', 'last');

    try {
        expect(($this->supervisor)()->run())->toBe(0);
    } finally {
        foreach ([SIGTERM, SIGINT, SIGUSR1, SIGUSR2, SIGCONT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
    }

    expect($this->received)->toBe(['last'])
        ->and(MqttLogger::where('published', false)->sole()->message)->toBe('last')
        ->and(app(BrokerRepository::class)->all())->toBeEmpty();
});

test('it saves when a watched topic had its last message', function () {
    config(['mqtt-broadcast.alerts.silent.default' => ['#' => 5]]);
    ($supervisor = ($this->supervisor)())->monitor();
    MqttBroadcast::publishSync('test', 'hello');
    monitorUntilReceived($this, $supervisor, 1);
    $supervisor->terminate();

    expect(DB::table('mqtt_topics')->sole()->topic)->toBe(MqttBroadcast::getTopic('test'));
});

test('processes share the messages, separate servers do not', function (array $config, int $copies) {
    config(['mqtt-broadcast.connections.default' => [...config('mqtt-broadcast.connections.default'), 'clientId' => null, 'qos' => 1, ...$config]]);
    $supervisors = [($this->supervisor)(), ($this->supervisor)()];
    $handled = [0, 0];
    $listen = function () use ($supervisors, &$handled) {
        foreach ($supervisors as $i => $supervisor) {
            $before = count($this->received);
            $supervisor->monitor();
            $handled[$i] += count($this->received) - $before;
        }
    };
    $listen();

    $sent = array_map(strval(...), range(1, 100));
    $publisher = app(MqttClientFactory::class)->create('default', 'publisher-'.Str::random(8));
    $publisher->connect();
    foreach ($sent as $message) {
        $publisher->publish(MqttBroadcast::getTopic('test'), $message, 1);
    }
    $publisher->loop(true, true, 5);
    $publisher->disconnect();

    $deadline = microtime(true) + 5;
    while (count($this->received) < 100 * $copies && microtime(true) < $deadline) {
        $listen();
    }
    // A copy too many would arrive now
    usleep(200_000);
    $listen();
    array_walk($supervisors, fn (BrokerSupervisor $supervisor) => $supervisor->terminate());

    expect($this->received)->toEqualCanonicalizing(array_merge(...array_fill(0, $copies, $sent)))
        ->and(min($handled))->toBeGreaterThan(0);
})->with([
    'processes of one server' => [['processes' => 2], 1],
    'servers that share' => [['shared' => true], 1],
    'servers that do not share' => [[], 2],
]);

test('it keeps messages while the queue is down', function (int $qos) {
    queueTheMessages();
    ($supervisor = ($this->supervisor)())->monitor();

    foreach (range(1, 30) as $number) {
        MqttBroadcast::publishSync('test', "message {$number}", 'default', $qos);
    }

    foreach (range(1, 20) as $pass) {
        $supervisor->monitor();
    }

    createJobsTable();
    $deadline = microtime(true) + 5;
    while (DB::table('jobs')->count() < 30 && microtime(true) < $deadline) {
        $supervisor->monitor();
    }
    $supervisor->monitor();
    $supervisor->terminate();

    expect(queuedMessages())->toBe(array_map(fn (int $number) => "message {$number}", range(1, 30)));
})->with([0, 1, 2]);

test('the broker sends a message again when the process dies before it is in the queue', function (int $qos) {
    queueTheMessages();
    ($supervisor = ($this->supervisor)())->monitor();
    MqttBroadcast::publishSync('test', 'smoke', 'default', $qos);
    monitorUntilReceived($this, $supervisor, 1);

    // Dies without a goodbye
    unset($supervisor);
    gc_collect_cycles();
    createJobsTable();

    $supervisor = ($this->supervisor)();
    $deadline = microtime(true) + 5;
    while (DB::table('jobs')->count() === 0 && microtime(true) < $deadline) {
        $supervisor->monitor();
    }
    $supervisor->monitor();
    $supervisor->terminate();

    // Confirmed now
    ($supervisor = ($this->supervisor)())->monitor();
    $supervisor->monitor();
    $supervisor->terminate();

    expect(queuedMessages())->toBe(['smoke']);
})->with([1, 2]);
