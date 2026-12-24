<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Factories\MqttClientFactory;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Supervisors\BrokerSupervisor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Started by mqtt-broadcast, once for every process of a connection.
 */
class MqttBroadcastSupervisorCommand extends Command
{
    protected $signature = 'mqtt-broadcast:supervisor {connection} {--name=}';

    protected $description = 'Listen to one connection';

    protected $hidden = true;

    public function handle(BrokerRepository $brokerRepository, MqttClientFactory $clientFactory): int
    {
        /** @var string $connection */
        $connection = $this->argument('connection');
        /** @var string|null $name */
        $name = $this->option('name');

        $supervisor = new BrokerSupervisor(
            $name ?? $brokerRepository->generateName(),
            $connection,
            $brokerRepository,
            $clientFactory,
            fn (string $type, string $line) => $this->output->writeln(OutputFormatter::escape("[$connection] $line")),
        );

        return $supervisor->run();
    }
}
