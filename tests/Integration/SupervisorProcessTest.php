<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Supervisors\SupervisorProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->output = [];
    $this->start = function (string $code) {
        $this->process = new SupervisorProcess(
            'host-abcd',
            'default',
            [PHP_BINARY, '-r', $code],
            app(BrokerRepository::class),
            function (string $type, string $line) {
                $this->output[] = $line;
            }
        );
        $this->process->monitor();

        return $this->process;
    };
});

afterEach(fn () => $this->process->waitUntilStopped(0));

function waitFor(callable $condition): void
{
    $deadline = microtime(true) + 5;

    while (! $condition() && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect($condition())->toBeTrue();
}

test('it starts a killed process again', function () {
    $process = ($this->start)('sleep(60);');
    $first = $process->pid();
    $process->monitor();
    expect($process->pid())->toBe($first);

    posix_kill($first, SIGKILL);
    waitFor(fn () => $process->pid() === null);
    $process->monitor();

    expect($process->pid())->toBeNull()
        ->and($this->output)->toHaveCount(1)
        ->and($this->output[0])->toContain('Starting it again in 1 s');

    waitFor(function () use ($process) {
        $process->monitor();

        return $process->pid() !== null;
    });
    expect($process->pid())->not->toBe($first);
});

test('it waits longer after every failed start', function () {
    $process = ($this->start)('exit(3);');

    waitFor(function () use ($process) {
        $process->monitor();

        return count($this->output) === 2;
    });

    expect($this->output[0])->toContain('code 3')->toContain('in 1 s')
        ->and($this->output[1])->toContain('in 2 s');
});

test('it does not start a process while paused', function () {
    $process = ($this->start)('sleep(60);');
    $process->pause();
    waitFor(fn () => $process->pid() === null);
    $process->monitor();
    usleep(1_100_000);
    $process->monitor();
    expect($process->pid())->toBeNull();

    $process->continue();
    $process->monitor();
    expect($process->pid())->not->toBeNull();
});

test('it kills a process that does not stop in time', function () {
    app(BrokerRepository::class)->create('host-abcd', 'default');
    $file = tempnam(sys_get_temp_dir(), 'mqtt');
    $process = ($this->start)("pcntl_signal(SIGTERM, SIG_IGN); unlink('{$file}'); while (true) { sleep(1); }");
    app(BrokerRepository::class)->create('host-abcd', 'default');
    waitFor(function () use ($file) {
        clearstatcache();

        return ! file_exists($file);
    });

    $process->terminate();
    $process->waitUntilStopped(microtime(true) + 0.3);

    waitFor(fn () => $process->pid() === null);
    expect(app(BrokerRepository::class)->find('host-abcd'))->toBeNull();
});
