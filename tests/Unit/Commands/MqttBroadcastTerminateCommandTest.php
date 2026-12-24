<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * ============================================================================
 * BASIC BEHAVIOR TESTS
 * ============================================================================
 */

/**
 * IMPORTANT TEST 1: Shows friendly message when no processes to terminate
 *
 * Real use case: User runs terminate command but no brokers are running
 * Expected: Info message, no error, SUCCESS exit code
 */
test('shows message when no processes to terminate', function () {
    // Setup: No broker processes in database
    // (RefreshDatabase ensures clean state)

    // Execute
    $this->artisan('mqtt-broadcast:terminate')
        ->expectsOutputToContain('No processes to terminate.')
        ->assertExitCode(0); // Always SUCCESS (best-effort)
});

/**
 * IMPORTANT TEST 2: Shows message when specific broker not found
 *
 * Real use case: User tries to terminate non-existent broker
 * Expected: Warning message, but still SUCCESS (not an error)
 */
test('shows warning when specific broker not found', function () {
    // Setup: No brokers running

    // Execute with specific broker argument
    $this->artisan('mqtt-broadcast:terminate', ['broker' => 'non-existent'])
        ->expectsOutputToContain('No processes found for broker [non-existent]')
        ->assertExitCode(0); // Still SUCCESS
});

/**
 * ============================================================================
 * TERMINATION LOGIC TESTS
 * ============================================================================
 */

/**
 * Start a process that looks like a supervisor, or like an unrelated program.
 */
function startFakeProcess(string ...$arguments): array
{
    $process = proc_open([PHP_BINARY, '-r', 'echo "ready"; sleep(30);', '--', ...$arguments], [1 => ['pipe', 'w']], $pipes);
    fread($pipes[1], 5);

    return [$process, proc_get_status($process)['pid']];
}

function createBroker(string $name, int $pid, string $connection = 'mqtt-1'): void
{
    BrokerProcess::factory()->create(['name' => $name, 'pid' => $pid, 'connection' => $connection]);
}

test('terminates a running supervisor once and removes its records', function () {
    [$process, $pid] = startFakeProcess('mqtt-broadcast');
    $hostname = ProcessIdentifier::hostname();
    createBroker("{$hostname}-aaaa", $pid, 'mqtt-1');
    createBroker("{$hostname}-bbbb", $pid, 'mqtt-2');

    $this->artisan('mqtt-broadcast:terminate')
        ->expectsOutputToContain('Sending TERM signal to 1 process(es)')
        ->assertExitCode(0);

    expect(proc_close($process))->not->toBe(0)
        ->and(BrokerProcess::count())->toBe(0);
});

test('terminates a master whose processes are all down', function () {
    [$process, $pid] = startFakeProcess('mqtt-broadcast');
    app(MasterSupervisorRepository::class)->update(ProcessIdentifier::masterName(), ['pid' => $pid]);

    $this->artisan('mqtt-broadcast:terminate')
        ->expectsOutputToContain('Sending TERM signal to 1 process(es)')
        ->assertExitCode(0);

    expect(proc_close($process))->not->toBe(0);
});

test('does not signal an unrelated process that reuses the pid', function () {
    [$process, $pid] = startFakeProcess('mqtt-broadcast:terminate');
    createBroker(ProcessIdentifier::hostname().'-aaaa', $pid);

    $this->artisan('mqtt-broadcast:terminate')
        ->expectsOutputToContain("Process {$pid} already terminated")
        ->assertExitCode(0);

    usleep(100_000);
    $running = proc_get_status($process)['running'];
    proc_terminate($process, SIGKILL);

    expect($running)->toBeTrue()
        ->and(BrokerProcess::count())->toBe(0);
});

test('leaves the processes of other machines alone', function () {
    $hostname = ProcessIdentifier::hostname();
    createBroker("{$hostname}-aaaa", 999999);
    createBroker("{$hostname}-2-bbbb", 999999);
    createBroker('other-machine-cccc', 999999);

    $this->artisan('mqtt-broadcast:terminate')->assertExitCode(0);

    expect(BrokerProcess::pluck('name')->all())->toBe(["{$hostname}-2-bbbb", 'other-machine-cccc']);
});

test('terminates only the given broker', function () {
    $hostname = ProcessIdentifier::hostname();
    createBroker("{$hostname}-aaaa", 999999, 'mqtt-primary');
    createBroker("{$hostname}-bbbb", 999998, 'mqtt-backup');

    $this->artisan('mqtt-broadcast:terminate', ['broker' => 'mqtt-primary'])
        ->expectsOutputToContain('Process 999999 already terminated')
        ->assertExitCode(0);

    expect(BrokerProcess::pluck('connection')->all())->toBe(['mqtt-backup']);
});

test('removes the cache entry of a killed master', function () {
    $masters = app(MasterSupervisorRepository::class);
    $name = ProcessIdentifier::masterName();
    $masters->update($name, ['pid' => 999999, 'updated_at' => now()->toIso8601String()]);
    createBroker(ProcessIdentifier::hostname().'-aaaa', 999999);

    $this->artisan('mqtt-broadcast:terminate')->assertExitCode(0);

    expect($masters->find($name))->toBeNull();
});

/**
 * ============================================================================
 * POSIX SIGNAL TESTS
 * ============================================================================
 */

/**
 * NOTE: Testing actual posix_kill() signal delivery is complex and requires
 * real processes. The command uses posix_kill() which is tested here for
 * availability, but actual signal delivery to running processes is verified
 * through integration/manual testing.
 *
 * The critical logic we test:
 * 1. Database cleanup happens first (before kill attempt)
 * 2. ESRCH error is handled gracefully
 * 3. Best-effort: command always returns SUCCESS
 */

/**
 * POSIX TEST 1: Verifies posix_kill is available and can send signals
 *
 * Real use case: Verify the extension works
 * Expected: posix_kill can send signal to current process
 */
test('posix_kill function is available and works', function () {
    // Test that we can send a harmless signal to ourselves
    $result = posix_kill(getmypid(), 0); // Signal 0 = just check if process exists

    expect($result)->toBeTrue();
});

/**
 * POSIX TEST 2: Verifies posix error functions are available
 *
 * Real use case: Command uses these to detect ESRCH
 * Expected: Error functions work correctly
 */
test('posix error functions are available', function () {
    // Try to kill non-existent process
    posix_kill(999999, SIGTERM);

    // Check error
    $errno = posix_get_last_error();
    $error = posix_strerror($errno);

    // ESRCH (3) = "No such process"
    expect($errno)->toBe(3);
    expect($error)->toContain('No such process');
});
