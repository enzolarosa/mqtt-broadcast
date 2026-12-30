<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Console\Command;

class MqttBroadcastContinueCommand extends Command
{
    protected $signature = 'mqtt-broadcast:continue {connection? : Only this connection, on every server}';

    protected $description = 'Continue the paused MQTT Broadcast supervisor on this machine, or one connection on every server';

    public function handle(MasterSupervisorRepository $masterRepository, BrokerRepository $brokerRepository): int
    {
        /** @var string|null $connection */
        $connection = $this->argument('connection');

        if ($connection !== null) {
            if (! $brokerRepository->connectionStates()->has($connection)) {
                $this->components->error("No supervisor listens to [$connection].");

                return Command::FAILURE;
            }

            $brokerRepository->continueConnection($connection);
            $this->components->info("Continuing [$connection]: every server connects to its broker again.");

            return Command::SUCCESS;
        }

        $name = ProcessIdentifier::masterName();
        $pid = $masterRepository->find($name)['pid'] ?? null;

        if (! $masterRepository->isRunningLocally($name) || ! ProcessIdentifier::isSupervisor($pid)) {
            $this->components->error('MQTT Broadcast is not running on this machine.');

            return Command::FAILURE;
        }

        if (! posix_kill($pid, SIGCONT)) {
            $this->components->error("Process $pid could not be signalled: ".posix_strerror(posix_get_last_error()));

            return Command::FAILURE;
        }

        $this->components->info('Continuing: the supervisor connects to its brokers again.');

        $paused = $brokerRepository->pausedConnections()->keys();

        if ($paused->isNotEmpty()) {
            $this->components->warn('Paused on every server, continue by name: '.$paused->implode(', '));
        }

        return Command::SUCCESS;
    }
}
