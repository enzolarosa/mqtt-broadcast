<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * These tests run the real command in a child process. An in-memory database and
 * the array cache are private to one process, so both sides share a SQLite file.
 */
beforeEach(function () {
    $this->requiresBroker();

    $this->processes = [];
    $this->databasePath = tempnam(sys_get_temp_dir(), 'mqtt-broadcast-');

    config([
        'database.default' => 'lifecycle',
        'database.connections.lifecycle' => [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'busy_timeout' => 5000,
        ],
        'mqtt-broadcast.logs.connection' => 'lifecycle',
        'mqtt-broadcast.failed_jobs.connection' => 'lifecycle',
    ]);

    $this->artisan('migrate', ['--database' => 'lifecycle'])->run();

    if (! Schema::hasTable('cache')) {
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
    }
});

afterEach(function () {
    foreach ($this->processes ?? [] as $process) {
        if (proc_get_status($process['handle'])['running']) {
            proc_terminate($process['handle'], SIGKILL);
        }

        proc_close($process['handle']);
    }

    if (isset($this->databasePath)) {
        // Testbench rolls its migrations back after this hook, when the file is gone
        config([
            'database.default' => 'testing',
            'mqtt-broadcast.logs.connection' => 'testing',
            'mqtt-broadcast.failed_jobs.connection' => 'testing',
        ]);
        DB::purge('lifecycle');
        array_map(unlink(...), glob($this->databasePath.'*'));
    }
});

/**
 * @return array{handle: resource, output: resource}
 */
function startMqttBroadcast(object $test, array $options = [], string $appEnv = 'production', array $env = []): array
{
    $handle = proc_open(
        [PHP_BINARY, __DIR__.'/../../vendor/bin/testbench', 'mqtt-broadcast', ...$options],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        dirname(__DIR__, 2),
        [
            ...getenv(),
            'APP_ENV' => $appEnv,
            // The manifests cached by this test run do not list the package itself
            'APP_PACKAGES_CACHE' => $test->databasePath.'.packages.php',
            'APP_SERVICES_CACHE' => $test->databasePath.'.services.php',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $test->databasePath,
            'CACHE_STORE' => 'database',
            'QUEUE_CONNECTION' => 'sync',
            'MQTT_LOG_CONNECTION' => 'sqlite',
            'MQTT_HOST' => '127.0.0.1',
            'MQTT_PORT' => '1883',
            ...$env,
        ]
    );

    stream_set_blocking($pipes[1], false);

    return $test->processes[] = ['handle' => $handle, 'output' => $pipes[1]];
}

function waitUntil(callable $condition, int $timeout = 10): bool
{
    $deadline = microtime(true) + $timeout;

    while (microtime(true) < $deadline) {
        if ($condition()) {
            return true;
        }

        usleep(100000);
    }

    return false;
}

function masterCacheEntries(): int
{
    return DB::table('cache')->where('key', 'like', '%mqtt-broadcast:master:%')->count();
}

function waitForStart(): void
{
    expect(waitUntil(fn () => BrokerProcess::count() > 0 && masterCacheEntries() > 0))
        ->toBeTrue('Process should register its broker and master within 10 seconds');
}

/**
 * Exit code of the process, or null if it is still running after the timeout.
 */
function waitForExit(array $process): ?int
{
    $exitCode = null;

    waitUntil(function () use ($process, &$exitCode) {
        $status = proc_get_status($process['handle']);
        $exitCode = $status['running'] ? null : $status['exitcode'];

        return ! $status['running'];
    });

    return $exitCode;
}

test('SIGTERM stops the process and cleans up its state', function () {
    $process = startMqttBroadcast($this);
    waitForStart();

    proc_terminate($process['handle'], SIGTERM);

    expect(waitForExit($process))->toBe(0)
        ->and(BrokerProcess::count())->toBe(0)
        ->and(masterCacheEntries())->toBe(0);
});

test('a killed process is started again, and all of them stop with the master', function () {
    $master = startMqttBroadcast($this, env: ['MQTT_PROCESSES' => '2']);
    expect(waitUntil(fn () => BrokerProcess::count() === 2))->toBeTrue();

    $pids = BrokerProcess::pluck('pid', 'name');
    posix_kill($pids->first(), SIGKILL);

    expect(waitUntil(fn () => BrokerProcess::count() === 2 && ! BrokerProcess::pluck('pid')->contains($pids->first())))->toBeTrue()
        ->and(BrokerProcess::pluck('pid', 'name')->keys()->sort()->values())->toEqual($pids->keys()->sort()->values());

    $running = BrokerProcess::pluck('pid');
    proc_terminate($master['handle'], SIGTERM);

    expect(waitForExit($master))->toBe(0)
        ->and(BrokerProcess::count())->toBe(0)
        ->and($running->filter(fn (int $pid) => ProcessIdentifier::isSupervisor($pid)))->toBeEmpty();
});

test('the process connects to the broker', function () {
    $process = startMqttBroadcast($this);
    $output = '';

    $connected = waitUntil(function () use ($process, &$output) {
        $output .= stream_get_contents($process['output']);

        return str_contains($output, 'Ready to receive messages');
    });

    expect($connected)->toBeTrue("Process did not connect. Output:\n{$output}");
});

test('second process fails when master already running', function () {
    startMqttBroadcast($this);
    waitForStart();

    $second = startMqttBroadcast($this);

    expect(waitForExit($second))->toBe(1)
        ->and(stream_get_contents($second['output']))->toContain('already running');
});

test('a master that was killed does not block a restart', function () {
    $killed = startMqttBroadcast($this);
    waitForStart();
    proc_terminate($killed['handle'], SIGKILL);
    waitForExit($killed);
    expect(waitUntil(fn () => BrokerProcess::count() === 0))->toBeTrue('The processes of a killed master should stop');

    startMqttBroadcast($this);

    expect(waitUntil(fn () => BrokerProcess::count() > 0))->toBeTrue();
});

test('health finds the running master', function () {
    config(['cache.default' => 'database', 'cache.stores.database.connection' => 'lifecycle', 'app.env' => 'local']);
    $this->app['env'] = 'local';
    startMqttBroadcast($this);
    waitForStart();

    $healthy = waitUntil(fn () => $this->getJson('/mqtt-broadcast/api/health')->json('checks.master_running.status') === 'pass');

    expect($healthy)->toBeTrue();
});

test('process respects environment option', function () {
    startMqttBroadcast($this, ['--environment=production'], appEnv: 'unconfigured');
    waitForStart();

    expect(BrokerProcess::sole()->connection)->toBe('default');
});

test('process fails gracefully with non-existent environment', function () {
    $process = startMqttBroadcast($this, ['--environment=non-existent']);

    expect(waitForExit($process))->toBe(1)
        ->and(stream_get_contents($process['output']))->toContain('No broker connections configured');
});

test('pause keeps the process alive without a connection, and continue connects again', function () {
    config(['cache.default' => 'database', 'cache.stores.database.connection' => 'lifecycle']);
    $process = startMqttBroadcast($this);
    $output = '';
    $connections = function () use ($process, &$output) {
        $output .= stream_get_contents($process['output']);

        return mb_substr_count($output, 'Ready to receive messages');
    };
    waitUntil(fn () => $connections() === 1);

    $this->artisan('mqtt-broadcast:pause')->assertExitCode(0);
    expect(waitUntil(fn () => BrokerProcess::sole()->state() === 'paused'))->toBeTrue();

    $heartbeat = BrokerProcess::sole()->last_heartbeat_at;
    expect(waitUntil(fn () => BrokerProcess::sole()->last_heartbeat_at > $heartbeat))->toBeTrue();

    $this->artisan('mqtt-broadcast:continue')->assertExitCode(0);
    expect(waitUntil(fn () => $connections() === 2))->toBeTrue("Process did not connect again. Output:\n{$output}")
        ->and(BrokerProcess::sole()->working)->toBeTrue();
});

test('a paused connection stays paused after a restart, on all of its processes', function () {
    $environment = ['MQTT_PROCESSES' => '2'];
    $paused = fn (): bool => BrokerProcess::count() === 2 && BrokerProcess::all()->every(fn (BrokerProcess $process) => $process->state() === 'paused');

    $first = startMqttBroadcast($this, env: $environment);
    expect(waitUntil(fn () => BrokerProcess::all()->filter(fn (BrokerProcess $process) => $process->state() === 'running')->count() === 2))->toBeTrue();

    config(['mqtt-broadcast.env' => 'production']);
    $this->artisan('mqtt-broadcast:pause default')->assertExitCode(0);
    expect(waitUntil($paused))->toBeTrue();

    proc_terminate($first['handle'], SIGTERM);
    waitForExit($first);
    $second = startMqttBroadcast($this, env: $environment);
    expect(waitUntil($paused))->toBeTrue()
        ->and(stream_get_contents($second['output']))->not->toContain('Connecting to broker');

    $this->artisan('mqtt-broadcast:continue default')->assertExitCode(0);
    expect(waitUntil(fn () => BrokerProcess::all()->every(fn (BrokerProcess $process) => $process->state() === 'running')))->toBeTrue();
});
