<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Console\Command;

class MqttBroadcastContinueCommand extends Command
{
    protected $signature = 'mqtt-broadcast:continue';

    protected $description = 'Continue the paused MQTT Broadcast supervisor on this machine';

    public function handle(MasterSupervisorRepository $masterRepository): int
    {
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

        return Command::SUCCESS;
    }
}
