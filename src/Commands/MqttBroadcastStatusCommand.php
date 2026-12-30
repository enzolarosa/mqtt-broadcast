<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use Illuminate\Console\Command;

class MqttBroadcastStatusCommand extends Command
{
    protected $signature = 'mqtt-broadcast:status';

    protected $description = 'Show the state of every connection';

    /**
     * Exit codes, as in Horizon: 0 running, 1 paused, 2 not running.
     */
    public function handle(BrokerRepository $brokerRepository): int
    {
        $states = $brokerRepository->connectionStates();

        $states->each(fn (string $state, string $connection) => $this->components->twoColumnDetail($connection, str_replace('_', ' ', $state)));

        $down = $brokerRepository->downConnections();

        if ($states->isEmpty() || $down->isNotEmpty()) {
            $this->components->error($states->isEmpty()
                ? 'No connections are configured for this environment.'
                : 'Not running: '.$down->implode(', '));

            return 2;
        }

        if ($states->contains('paused')) {
            $this->components->warn('Paused: '.$states->filter(fn (string $state) => $state === 'paused')->keys()->implode(', '));

            return 1;
        }

        $this->components->info('MQTT Broadcast is running.');

        return Command::SUCCESS;
    }
}
