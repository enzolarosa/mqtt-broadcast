<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Console\Command;

class MqttBroadcastPauseCommand extends Command
{
    protected $signature = 'mqtt-broadcast:pause';

    protected $description = 'Pause the MQTT Broadcast supervisor on this machine';

    public function handle(MasterSupervisorRepository $masterRepository): int
    {
        $name = ProcessIdentifier::masterName();
        $pid = $masterRepository->find($name)['pid'] ?? null;

        if (! $masterRepository->isRunningLocally($name) || ! ProcessIdentifier::isSupervisor($pid)) {
            $this->components->error('MQTT Broadcast is not running on this machine.');

            return Command::FAILURE;
        }

        if (! posix_kill($pid, SIGUSR2)) {
            $this->components->error("Process $pid could not be signalled: ".posix_strerror(posix_get_last_error()));

            return Command::FAILURE;
        }

        $this->components->info('Pausing: the supervisor disconnects from its brokers.');

        return Command::SUCCESS;
    }
}
