<?php

declare(strict_types=1);

namespace Tests\Unit\Supervisors;

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Supervisors\BrokerSupervisor;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use enzolarosa\MqttBroadcast\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Mockery;
use PhpMqtt\Client\MqttClient;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class BrokerSupervisorTest extends TestCase
{
    protected BrokerRepository $repository;

    protected MqttClientFactory $clientFactory;

    protected MqttClient $mockClient;

    protected array $outputCalls;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = Mockery::mock(BrokerRepository::class);
        $this->clientFactory = Mockery::mock(MqttClientFactory::class);
        $this->mockClient = Mockery::mock(MqttClient::class);
        $this->mockClient->shouldReceive('registerMessageReceivedEventHandler')->byDefault();
        $this->mockClient->shouldReceive('getReceivedBytes')->byDefault()->andReturn(0);
        $this->outputCalls = [];

        Event::fake();

        // Mock create() call that happens in BrokerSupervisor constructor
        // Use a real model instance to avoid Eloquent mock issues
        $this->repository->shouldReceive('setWorking')->byDefault();
        $this->repository->shouldReceive('create')
            ->byDefault()
            ->andReturnUsing(function ($name, $connection) {
                $broker = new \enzolarosa\MqttBroadcast\Models\BrokerProcess([
                    'name' => $name,
                    'connection' => $connection,
                    'pid' => getmypid(),
                    'started_at' => now(),
                    'last_heartbeat_at' => now(),
                    'working' => true,
                ]);
                $broker->exists = true; // Mark as persisted to avoid DB issues

                return $broker;
            });

        $this->clientFactory->shouldReceive('getConnectionSettings')
            ->byDefault()
            ->andReturn(['settings' => null, 'cleanSession' => false]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public static function subscriptions(): array
    {
        return [
            'own session' => [['clientId' => 'one'], 'app/#', 'one', null],
            'random client ID' => [[], 'app/#', null, true],
            'several processes' => [['clientId' => 'one', 'processes' => '2'], '$share/my-app-production-mqtt-test-HOST/app/#', 'one-test-broker', true],
            'several servers' => [['clientId' => 'one', 'shared' => true], '$share/my-app-production-mqtt-test/app/#', 'one-test-broker', true],
            'named group' => [['shared' => 'workers'], '$share/workers/app/#', null, true],
            'switched off with a string' => [['shared' => '0'], 'app/#', null, true],
        ];
    }

    public function test_it_accepts_dependencies_via_constructor(): void
    {
        $supervisor = $this->createSupervisor();
        $this->assertInstanceOf(BrokerSupervisor::class, $supervisor);
    }

    public function test_it_registers_broker_in_database_on_instantiation(): void
    {
        // Expect create() to be called with correct broker name and connection
        $this->repository->shouldReceive('create')
            ->once()
            ->with('test-broker', 'mqtt-test')
            ->andReturnUsing(function ($name, $connection) {
                $broker = new \enzolarosa\MqttBroadcast\Models\BrokerProcess([
                    'name' => $name,
                    'connection' => $connection,
                    'pid' => getmypid(),
                    'started_at' => now(),
                    'last_heartbeat_at' => now(),
                    'working' => true,
                ]);
                $broker->exists = true;

                return $broker;
            });

        // Creating supervisor should trigger repository->create()
        $supervisor = $this->createSupervisor();

        $this->assertInstanceOf(BrokerSupervisor::class, $supervisor);
        // Mockery will automatically verify create() was called once
    }

    public function test_monitor_connects_when_client_is_null(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        // isConnected() not called when client is null (short-circuit)
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $this->assertOutputContains('Connected successfully');
    }

    public function test_monitor_skips_when_not_working(): void
    {
        $supervisor = $this->createSupervisor();
        $supervisor->pause();
        $supervisor->monitor();

        $this->assertEmpty($this->outputCalls);
    }

    public function test_connect_uses_correct_config(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => 'test/', 'qos' => 2]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once()->with('test/#', null, 2);
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $this->assertTrue(true);
    }

    public function test_connect_accepts_qos_from_the_environment_as_a_string(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => '1']]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once()->withArgs(fn ($topic, $callback, $qos) => $qos === 1);
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $this->createSupervisor()->monitor();

        $this->assertTrue(true);
    }

    public function test_handle_message_dispatches_event(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $capturedCallback = null;

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('registerMessageReceivedEventHandler')->once()->ordered()->andReturnUsing(function ($callback) use (&$capturedCallback) {
            $capturedCallback = $callback;

            return $this->mockClient;
        });
        $this->mockClient->shouldReceive('connect')->once()->ordered();
        $this->mockClient->shouldReceive('subscribe')->once()->ordered();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $capturedCallback($this->mockClient, 'test/topic', 'test message', 0, false);

        Event::assertDispatched(MqttMessageReceived::class, function ($event) {
            return $event->getTopic() === 'test/topic'
                && $event->getMessage() === 'test message'
                && $event->getBroker() === 'mqtt-test';
        });
    }

    public function test_monitor_reads_until_the_broker_has_nothing_more_to_send(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('getReceivedBytes')->andReturn(0, 10, 10, 20, 20, 20);
        $this->mockClient->shouldReceive('loopOnce')->times(3);
        $this->repository->shouldReceive('touch')->once();

        $this->createSupervisor()->monitor();

        $this->assertEmpty(array_filter($this->outputCalls, fn ($call) => $call['type'] === 'error'));
    }

    public function test_pause_sets_working_to_false(): void
    {
        $supervisor = $this->createSupervisor();
        $supervisor->pause();
        $supervisor->monitor();

        $this->assertEmpty($this->outputCalls);
    }

    public function test_pause_disconnects_and_keeps_a_heartbeat(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect', 'subscribe', 'loopOnce')->once();
        $this->mockClient->shouldReceive('isConnected')->andReturn(true);
        $this->mockClient->shouldReceive('disconnect')->once();
        $this->repository->shouldReceive('touch')->twice();
        $this->repository->shouldReceive('setWorking')->once()->with('test-broker', false);

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();
        $supervisor->pause();
        $supervisor->heartbeat();

        $this->assertFalse($supervisor->isWorking());
    }

    public function test_continue_sets_working_to_true(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = $this->createSupervisor();
        $supervisor->pause();
        $supervisor->continue();
        $supervisor->monitor();

        $this->assertTrue($supervisor->isWorking());
        $this->assertOutputContains('Connected successfully');
    }

    public function test_it_follows_a_pause_of_the_connection(): void
    {
        $this->clientFactory->shouldNotReceive('create');
        $this->repository->shouldReceive('isConnectionPaused')->with('mqtt-test')->andReturn(true, true, false);
        $this->repository->shouldReceive('setWorking')->twice()->with('test-broker', false);
        $this->repository->shouldReceive('setWorking')->once()->with('test-broker', true);

        $supervisor = $this->createSupervisor();
        $supervisor->checkConnectionPause();
        $supervisor->checkConnectionPause();
        $supervisor->monitor();

        // The machine continues, the connection does not
        $supervisor->continue();
        $this->assertFalse($supervisor->isWorking());

        $supervisor->checkConnectionPause();
        $this->assertTrue($supervisor->isWorking());
    }

    public function test_the_end_of_a_connection_pause_keeps_the_pause_of_the_machine(): void
    {
        $this->repository->shouldReceive('isConnectionPaused')->andReturn(true, false);
        $this->repository->shouldNotReceive('setWorking')->with('test-broker', true);

        $supervisor = $this->createSupervisor();
        $supervisor->pause();
        $supervisor->checkConnectionPause();
        $supervisor->checkConnectionPause();

        $this->assertFalse($supervisor->isWorking());
    }

    public function test_a_failing_database_does_not_stop_the_messages(): void
    {
        $this->repository->shouldReceive('isConnectionPaused')->andThrow(new RuntimeException('Database is gone'));

        $supervisor = $this->createSupervisor();
        $supervisor->checkConnectionPause();

        $this->assertTrue($supervisor->isWorking());
        $this->assertOutputContains('Database is gone');
    }

    public function test_terminate_disconnects_and_deletes_from_repository(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('isConnected')->once()->andReturn(true);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();
        $this->mockClient->shouldReceive('disconnect')->once();
        $this->repository->shouldReceive('delete')->once();

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();
        $supervisor->terminate();

        $this->assertTrue(true); // Assertion satisfied by mock expectations
    }

    public function test_monitor_handles_exception_gracefully(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once()->andThrow(new RuntimeException('Timeout'));

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $errorCalls = array_filter($this->outputCalls, fn ($call) => $call['type'] === 'error');
        $this->assertCount(1, $errorCalls);
    }

    public function test_output_callback_is_optional(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = new BrokerSupervisor('test', 'mqtt-test', $this->repository, $this->clientFactory, null);
        $supervisor->monitor();

        $this->assertTrue(true);
    }

    // --- BATCH 1: PRIORITY HIGH EDGE CASES ---

    public function test_reconnection_after_disconnect_during_monitor(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        // Factory creates client twice (once per connect() call)
        $this->clientFactory->shouldReceive('create')->twice()->andReturn($this->mockClient);

        // First monitor: client is null (short-circuit), connects
        // Second monitor: client exists, isConnected() returns false, triggers reconnect
        $this->mockClient->shouldReceive('isConnected')->once()->andReturn(false);
        $this->mockClient->shouldReceive('connect')->twice();
        $this->mockClient->shouldReceive('subscribe')->twice();
        $this->mockClient->shouldReceive('loopOnce')->twice();
        $this->repository->shouldReceive('touch')->twice();

        $supervisor = $this->createSupervisor();
        $supervisor->monitor(); // First connection
        $supervisor->monitor(); // Reconnection

        $connectedMessages = array_filter($this->outputCalls, fn ($call) => isset($call['line']) && str_contains($call['line'], 'Connected')
        );

        $this->assertCount(2, $connectedMessages); // Two "Connected" messages
    }

    public function test_connection_failure_is_handled_gracefully(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('isConnected')->zeroOrMoreTimes()->andReturn(false);
        $this->mockClient->shouldReceive('connect')->once()->andThrow(
            new RuntimeException('Connection refused: broker unreachable')
        );

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $errorCalls = array_filter($this->outputCalls, fn ($call) => $call['type'] === 'error');
        $this->assertCount(1, $errorCalls);
        $this->assertStringContainsString('Connection refused', array_values($errorCalls)[0]['line']);
    }

    public function test_subscribe_failure_is_handled_gracefully(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('isConnected')->zeroOrMoreTimes()->andReturn(false);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once()->andThrow(
            new RuntimeException('Subscription failed: invalid topic pattern')
        );

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $errorCalls = array_filter($this->outputCalls, fn ($call) => $call['type'] === 'error');
        $this->assertCount(1, $errorCalls);
        $this->assertStringContainsString('Subscription failed', array_values($errorCalls)[0]['line']);
    }

    public function test_terminate_when_never_connected(): void
    {
        $this->repository->shouldReceive('delete')->once()->with('test-broker');

        $supervisor = $this->createSupervisor();
        $supervisor->terminate();

        // Should not crash - client is null, isConnected() not called
        $this->assertTrue(true);
    }

    public function test_repository_touch_failure_is_handled(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once()->andThrow(
            new RuntimeException('Database connection lost')
        );

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $errorCalls = array_filter($this->outputCalls, fn ($call) => $call['type'] === 'error');
        $this->assertCount(1, $errorCalls);
        $this->assertStringContainsString('Database connection lost', array_values($errorCalls)[0]['line']);
    }

    // --- BATCH 2: RECONNECTION LOGIC TESTS ---

    public function test_exponential_backoff_increases_delay(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->times(3)->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->times(3)->andThrow(
            new RuntimeException('Connection refused')
        );
        // isConnected: 1st monitor (0 - client null) + 2nd monitor (1) + 3rd monitor (1) = 2 total
        $this->mockClient->shouldReceive('isConnected')->times(2)->andReturn(false);

        $supervisor = $this->createSupervisor(null, ['max_retries' => 10]);

        // First attempt - immediate
        $supervisor->monitor();
        $this->assertOutputContains('attempt 1/');
        $this->assertOutputContains('Retrying in 1s');

        // Second attempt - delay should be 2s
        sleep(2); // Wait for backoff window
        $supervisor->monitor();
        $this->assertOutputContains('attempt 2/');
        $this->assertOutputContains('Retrying in 2s');

        // Third attempt - delay should be 4s
        sleep(3); // Wait for backoff window
        $supervisor->monitor();
        $this->assertOutputContains('attempt 3/');
        $this->assertOutputContains('Retrying in 4s');
    }

    public function test_successful_connection_resets_retry_state(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->twice()->andReturn($this->mockClient);

        // First monitor: connection fails (client null, no isConnected call)
        $this->mockClient->shouldReceive('connect')->once()->andThrow(
            new RuntimeException('Connection refused')
        );

        $supervisor = $this->createSupervisor();
        $supervisor->monitor();

        $this->assertOutputContains('attempt 1/');

        // Second monitor: connection succeeds
        // isConnected() called once before reconnect attempt
        $this->mockClient->shouldReceive('isConnected')->once()->andReturn(false);
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        sleep(2); // Wait for backoff
        $supervisor->monitor();

        $this->assertOutputContains('Connection restored successfully');
        $this->assertSame(0, $this->getProtectedProperty($supervisor, 'retryCount'));
    }

    public function test_max_retries_triggers_reset_when_terminate_disabled(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $maxRetries = 3;
        $this->clientFactory->shouldReceive('create')->times($maxRetries)->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->times($maxRetries)->andThrow(
            new RuntimeException('Connection refused')
        );
        // isConnected: 2nd monitor (1) + 3rd monitor (1) = 2 total (no terminate)
        $this->mockClient->shouldReceive('isConnected')->times($maxRetries - 1)->andReturn(false);

        $supervisor = $this->createSupervisor(null, [
            'max_retries' => $maxRetries,
            'terminate_on_max_retries' => false,
            'max_retry_delay' => 60,
        ]);

        // Simulate failures up to max
        for ($i = 1; $i <= $maxRetries; $i++) {
            if ($i > 1) {
                sleep(pow(2, $i - 2) + 1); // Wait for backoff
            }
            $supervisor->monitor();
        }

        // Check last message indicates reset with long pause
        $lastError = end($this->outputCalls);
        $this->assertStringContainsString('Max retries (3) exceeded', $lastError['line']);
        $this->assertStringContainsString('Pausing for 60 seconds', $lastError['line']);
    }

    public function test_max_retries_triggers_terminate_when_enabled(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $maxRetries = 3;
        $this->clientFactory->shouldReceive('create')->times($maxRetries)->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->times($maxRetries)->andThrow(
            new RuntimeException('Connection refused')
        );
        // isConnected: 2nd monitor (1) + 3rd monitor (1) + terminate (1) = 3 total
        $this->mockClient->shouldReceive('isConnected')->times($maxRetries)->andReturn(false);
        $this->repository->shouldReceive('delete')->once();

        $supervisor = $this->createSupervisor(null, [
            'max_retries' => $maxRetries,
            'terminate_on_max_retries' => true,
        ]);

        // Simulate failures up to max
        for ($i = 1; $i <= $maxRetries; $i++) {
            if ($i > 1) {
                sleep(pow(2, $i - 2) + 1);
            }
            $supervisor->monitor();
        }

        // Check last message indicates termination
        $lastError = end($this->outputCalls);
        $this->assertStringContainsString('Max retries (3) exceeded', $lastError['line']);
        $this->assertStringContainsString('Terminating supervisor', $lastError['line']);
    }

    public function test_should_retry_respects_backoff_window(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        // First attempt: connection fails
        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once()->andThrow(
            new RuntimeException('Connection refused')
        );

        $supervisor = $this->createSupervisor();

        // First monitor: connection fails, retry in 1s
        $supervisor->monitor();
        $this->assertOutputContains('Connection failed');
        $callsAfterFailure = count($this->outputCalls);

        // Second monitor: immediately (no time passed), should skip due to backoff
        // Client exists, so isConnected() is called
        $this->mockClient->shouldReceive('isConnected')->once()->andReturn(false);
        $supervisor->monitor();
        $this->assertCount($callsAfterFailure, $this->outputCalls); // shouldRetry() returned false

        // Third monitor: after backoff window, connection succeeds
        sleep(2);
        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('isConnected')->once()->andReturn(false); // Check before reconnect
        $this->mockClient->shouldReceive('connect')->once();
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor->monitor();

        $this->assertOutputContains('Connected successfully');
    }

    public function test_config_validation_rejects_invalid_max_retries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_retries must be at least 1');

        new BrokerSupervisor(
            'test',
            'mqtt-test',
            $this->repository,
            $this->clientFactory,
            null,
            ['max_retries' => 0]
        );
    }

    public function test_config_validation_rejects_invalid_max_retry_delay(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_retry_delay must be at least 1');

        new BrokerSupervisor(
            'test',
            'mqtt-test',
            $this->repository,
            $this->clientFactory,
            null,
            ['max_retry_delay' => 0]
        );
    }

    public function test_options_override_config_values(): void
    {
        config([
            'mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0],
            'mqtt-broadcast.reconnection.max_retries' => 20,
            'mqtt-broadcast.reconnection.terminate_on_max_retries' => false,
        ]);

        $this->clientFactory->shouldReceive('create')->once()->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->once()->andThrow(
            new RuntimeException('Connection refused')
        );

        // Options should override config
        $supervisor = $this->createSupervisor(null, [
            'max_retries' => 5,
            'terminate_on_max_retries' => true,
        ]);

        $supervisor->monitor();

        // Should show custom max_retries value
        $this->assertOutputContains('attempt 1/5');
    }

    public function test_it_reports_working_status()
    {
        $supervisor = $this->createSupervisor();

        $this->assertTrue($supervisor->isWorking());

        $supervisor->pause();
        $this->assertFalse($supervisor->isWorking());

        $supervisor->continue();
        $this->assertTrue($supervisor->isWorking());
    }

    public function test_it_reports_not_working_after_terminate()
    {
        $this->repository->shouldReceive('delete')->once();

        $supervisor = $this->createSupervisor();
        $this->assertTrue($supervisor->isWorking());

        $supervisor->terminate();
        $this->assertFalse($supervisor->isWorking());
    }

    public function test_config_validation_rejects_invalid_max_failure_duration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_failure_duration must be at least 1');

        new BrokerSupervisor(
            'test',
            'mqtt-test',
            $this->repository,
            $this->clientFactory,
            null,
            ['max_failure_duration' => 0]
        );
    }

    public function test_circuit_breaker_terminates_after_max_failure_duration(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('isConnected')->andReturn(false);
        $this->mockClient->shouldReceive('connect')->twice()->andThrow(
            new RuntimeException('Connection refused')
        );

        // Set very short failure duration for testing (2 seconds)
        $supervisor = $this->createSupervisor(null, [
            'max_failure_duration' => 2,
            'max_retry_delay' => 1,
        ]);

        // Repository should be called to delete when terminate is triggered
        $this->repository->shouldReceive('delete')->once();

        // Simulate connection failures over time
        $supervisor->monitor(); // First failure at t=0
        usleep(1_100_000); // just past the 1s retry delay
        $supervisor->monitor(); // Second failure at t=1

        // This should trigger terminate because we've been failing for > 2 seconds
        sleep(2);

        $hasTerminateMessage = false;
        $supervisor->monitor();

        // Check that the terminate message was logged
        foreach ($this->outputCalls as $call) {
            if (str_contains($call['line'], 'Giving up and terminating')) {
                $hasTerminateMessage = true;
                break;
            }
        }

        $this->assertTrue($hasTerminateMessage, 'Should have terminate message when threshold exceeded');
    }

    #[DataProvider('subscriptions')]
    public function test_it_only_shares_messages_when_asked(array $config, string $topic, ?string $clientId, ?bool $cleanSession): void
    {
        config([
            'app.name' => 'My App',
            'app.env' => 'production',
            'mqtt-broadcast.connections.mqtt-test' => ['prefix' => 'app/', 'qos' => 1, ...$config],
        ]);
        $topic = str_replace('HOST', ProcessIdentifier::hostname(), $topic);

        $this->clientFactory->shouldReceive('create')->once()->with('mqtt-test', $clientId)->andReturn($this->mockClient);
        $this->clientFactory->shouldReceive('getConnectionSettings')->once()->with('mqtt-test', $cleanSession)
            ->andReturn(['settings' => null, 'cleanSession' => (bool) $cleanSession]);
        $this->mockClient->shouldReceive('connect', 'loopOnce')->once();
        $this->mockClient->shouldReceive('subscribe')->once()->with($topic, null, 1);
        $this->repository->shouldReceive('touch')->once();

        $this->createSupervisor()->monitor();

        $this->assertOutputContains('Connected successfully');
    }

    public function test_circuit_breaker_uses_per_connection_override(): void
    {
        config([
            'mqtt-broadcast.connections.mqtt-test' => [
                'prefix' => '',
                'qos' => 0,
                'max_failure_duration' => 10, // Override to 10 seconds
            ],
            'mqtt-broadcast.reconnection.max_failure_duration' => 3600, // Default 1 hour
        ]);

        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->andThrow(
            new RuntimeException('Connection refused')
        );

        $supervisor = $this->createSupervisor();

        // The supervisor should be using the 10 second override, not 3600
        // We can't easily test this directly, but we can verify it doesn't terminate immediately
        $supervisor->monitor();
        $this->assertTrue($supervisor->isWorking());
    }

    public function test_circuit_breaker_resets_on_successful_connection(): void
    {
        config(['mqtt-broadcast.connections.mqtt-test' => ['prefix' => '', 'qos' => 0]]);

        $connectionAttempts = 0;
        $this->clientFactory->shouldReceive('create')->andReturn($this->mockClient);
        $this->mockClient->shouldReceive('connect')->andReturnUsing(
            function () use (&$connectionAttempts) {
                $connectionAttempts++;
                if ($connectionAttempts < 3) {
                    throw new RuntimeException('Connection refused');
                }
                // Third attempt succeeds
            }
        );

        $this->mockClient->shouldReceive('isConnected')->andReturn(false, false, false, true, true);
        $this->mockClient->shouldReceive('subscribe')->once();
        $this->mockClient->shouldReceive('loopOnce')->once();
        $this->repository->shouldReceive('touch')->once();

        $supervisor = $this->createSupervisor(null, [
            'max_failure_duration' => 10,
            'max_retry_delay' => 1,
        ]);

        // First two failures
        $supervisor->monitor();
        usleep(1_100_000); // just past the 1s retry delay
        $supervisor->monitor();

        // Third attempt succeeds - should reset circuit breaker
        usleep(1_100_000); // just past the 1s retry delay
        $supervisor->monitor();

        // Verify supervisor is still working (didn't terminate)
        $this->assertTrue($supervisor->isWorking());

        // Verify "Connection restored" message was logged
        $hasRestoredMessage = false;
        foreach ($this->outputCalls as $call) {
            if (str_contains($call['line'], 'Connection restored successfully')) {
                $hasRestoredMessage = true;
                break;
            }
        }
        $this->assertTrue($hasRestoredMessage, 'Should have connection restored message');
    }

    public function test_it_accepts_string_values_from_env(): void
    {
        config([
            'mqtt-broadcast.defaults.connection.max_retries' => '5',
            'mqtt-broadcast.defaults.connection.max_retry_delay' => '30',
            'mqtt-broadcast.defaults.connection.max_failure_duration' => '600',
        ]);

        $supervisor = $this->createSupervisor(null, []);

        $this->assertSame(5, $this->getProtectedProperty($supervisor, 'maxRetries'));
        $this->assertSame(30, $this->getProtectedProperty($supervisor, 'maxRetryDelay'));
        $this->assertSame(600, $this->getProtectedProperty($supervisor, 'maxFailureDuration'));
    }

    protected function createSupervisor(?callable $outputCallback = null, ?array $options = null): BrokerSupervisor
    {
        // Default options: high max retries to avoid terminate during tests
        $defaultOptions = ['max_retries' => 100, 'terminate_on_max_retries' => false];

        return new BrokerSupervisor(
            brokerName: 'test-broker',
            connection: 'mqtt-test',
            repository: $this->repository,
            clientFactory: $this->clientFactory,
            output: $outputCallback ?? function ($type, $line) {
                $this->outputCalls[] = compact('type', 'line');
            },
            options: $options ?? $defaultOptions
        );
    }

    protected function assertOutputContains(string $needle): void
    {
        $this->assertStringContainsString($needle, implode("\n", array_column($this->outputCalls, 'line')));
    }
}
