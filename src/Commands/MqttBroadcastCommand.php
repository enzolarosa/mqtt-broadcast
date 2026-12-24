<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Supervisors\MasterSupervisor;
use enzolarosa\MqttBroadcast\Supervisors\SupervisorProcess;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

#[AsCommand(name: 'mqtt-broadcast', description: 'Start MQTT Broadcast supervisors')]
class MqttBroadcastCommand extends Command
{
    /**
     * The command signature.
     *
     * @var string
     */
    public $signature = 'mqtt-broadcast
                        {--environment= : The environment name (defaults to config or app.env)}';

    /**
     * The command description.
     *
     * @var string
     */
    protected $description = 'Start the MQTT Broadcast supervisor';

    /**
     * Execute the console command.
     *
     * Follows Laravel Horizon pattern:
     * - Reads environment from option or config
     * - Loads broker connections from config
     * - Starts the processes of every connection
     * - Orchestrates with MasterSupervisor
     * - Returns proper exit codes
     *
     * @param  MasterSupervisorRepository  $masterRepository  Repository for master state
     * @param  BrokerRepository  $brokerRepository  Repository for broker persistence
     * @param  MqttClientFactory  $clientFactory  Factory for MQTT client creation
     * @return int Exit code (0 = success, 1 = failure)
     */
    public function handle(
        MasterSupervisorRepository $masterRepository,
        BrokerRepository $brokerRepository,
        MqttClientFactory $clientFactory
    ): int {
        $masterName = ProcessIdentifier::masterName();

        // Check if a master supervisor is already running on this machine
        if ($masterRepository->isRunningLocally($masterName)) {
            $this->components->warn('A master supervisor is already running on this machine.');

            return Command::FAILURE;
        }

        // Determine environment (option > config > app.env)
        $environment = $this->option('environment')
            ?? config('mqtt-broadcast.env')
            ?? config('app.env');

        // Get broker connections for this environment
        $connections = $this->getEnvironmentConnections($environment);

        if (empty($connections)) {
            $this->components->error("No broker connections configured for environment [$environment]");
            $this->line('Check config/mqtt-broadcast.php -> environments section');

            return Command::FAILURE;
        }

        // Validate all connection configurations before starting
        $validationErrors = [];
        foreach ($connections as $connection) {
            try {
                $clientFactory->create($connection);
            } catch (Throwable $e) {
                $validationErrors[$connection] = $e->getMessage();
            }
        }

        if (! empty($validationErrors)) {
            $this->components->error('Configuration validation failed for the following connections:');
            $this->newLine();

            foreach ($validationErrors as $connection => $error) {
                $this->line("  <fg=red>✗</> <fg=yellow>{$connection}</>: {$error}");
            }

            $this->newLine();
            $this->line('Fix the configuration errors and try again.');

            return Command::FAILURE;
        }

        // Create master supervisor
        $master = new MasterSupervisor($masterName, $masterRepository);

        // Set output callback for master
        $master->setOutput(function ($type, $line) {
            $this->output->writeln(OutputFormatter::escape($line));
        });

        $brokerRepository->deleteKilled();

        foreach ($connections as $connection) {
            $processes = max(1, (int) config("mqtt-broadcast.connections.{$connection}.processes", 1));

            for ($i = 0; $i < $processes; $i++) {
                $name = $brokerRepository->generateName();

                $master->addSupervisor(new SupervisorProcess(
                    $name,
                    $connection,
                    [PHP_BINARY, $_SERVER['SCRIPT_FILENAME'], 'mqtt-broadcast:supervisor', $connection, "--name={$name}"],
                    $brokerRepository,
                    fn ($type, $line) => $this->output->writeln(OutputFormatter::escape($line))
                ));
            }
        }

        // Display startup information
        $this->components->info(sprintf(
            'MQTT Broadcast started successfully for %d broker(s) in [%s] environment.',
            count($connections),
            $environment
        ));

        $this->line('Brokers: '.implode(', ', $connections));
        $this->newLine();

        // Register SIGINT handler for graceful shutdown (Ctrl+C)
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, function () use ($master) {
            $this->output->writeln('');
            $this->components->info('Shutting down...');

            return $master->terminate();
        });

        // Start monitoring (blocking, never returns normally)
        $master->monitor();
    }

    /**
     * Get broker connections configured for the given environment.
     *
     * Lazy validation approach (Horizon-style):
     * - Returns connections as-is from config
     * - If connection invalid, MqttClientFactory will throw exception
     * - Lets the system fail naturally with descriptive error
     *
     * @param  string  $environment  The environment name
     * @return array<string> Array of connection names
     */
    protected function getEnvironmentConnections(string $environment): array
    {
        $environments = config('mqtt-broadcast.environments', []);

        // Return connections for this environment, or empty array
        return $environments[$environment] ?? [];
    }
}
