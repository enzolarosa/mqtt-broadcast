<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use enzolarosa\MqttBroadcast\Repositories\MasterSupervisorRepository;
use enzolarosa\MqttBroadcast\Support\ProcessIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'mqtt-broadcast:terminate', description: 'Terminate MQTT Broadcast supervisors')]
class MqttBroadcastTerminateCommand extends Command
{
    /**
     * The command signature.
     *
     * @var string
     */
    public $signature = 'mqtt-broadcast:terminate
                        {broker? : Optional specific broker connection to terminate}';

    /**
     * The command description.
     *
     * @var string
     */
    protected $description = 'Terminate the MQTT Broadcast supervisors';

    /**
     * Execute the console command.
     *
     * Terminates MQTT Broadcast supervisor processes:
     * - Without argument: terminates ALL brokers on this machine
     * - With argument: terminates the processes of one broker, which the master starts again
     * - Sends SIGTERM signal for graceful shutdown
     * - Cleans up both broker DB records and master cache state
     * - Continues on errors (best-effort cleanup)
     *
     * @param  BrokerRepository  $brokerRepository  Repository for broker persistence
     * @param  MasterSupervisorRepository  $masterRepository  Repository for master state
     * @return int Exit code (always SUCCESS - best-effort operation)
     */
    public function handle(
        BrokerRepository $brokerRepository,
        MasterSupervisorRepository $masterRepository
    ): int {
        $targetBroker = $this->argument('broker');
        $hostname = ProcessIdentifier::hostname();

        // Get all brokers for this machine
        $brokers = collect($brokerRepository->all())
            ->filter(fn ($broker) => Str::beforeLast($broker->name, '-') === $hostname);

        // Filter by specific broker if requested
        if ($targetBroker) {
            $brokers = $brokers->filter(fn ($broker) => $broker->connection === $targetBroker);

            if ($brokers->isEmpty()) {
                $this->components->warn("No processes found for broker [$targetBroker]");

                return Command::SUCCESS;
            }
        }

        // The master goes first, or it would start the others again
        $master = $targetBroker ? null : ($masterRepository->find(ProcessIdentifier::masterName())['pid'] ?? null);

        if ($brokers->isEmpty() && $master === null) {
            $this->components->info('No processes to terminate.');

            return Command::SUCCESS;
        }

        // Records of a killed process stay behind, and their PID may be reused by now
        [$running, $stopped] = $brokers->pluck('pid')->prepend($master)->filter()->unique()
            ->partition(fn (int $pid) => ProcessIdentifier::isSupervisor($pid));

        $brokers->each(fn ($broker) => $brokerRepository->delete($broker->name));

        $stopped->each(fn (int $pid) => $this->components->info("Process $pid already terminated"));

        if ($running->isNotEmpty()) {
            $this->components->info(sprintf('Sending TERM signal to %d process(es).', $running->count()));
        }

        $running->each(function (int $pid) {
            $this->components->task("Process: $pid", fn () => posix_kill($pid, SIGTERM));
        });

        // A running master removes its own entry, a killed one cannot
        $masterName = ProcessIdentifier::masterName();

        if (! $masterRepository->isRunningLocally($masterName)) {
            $masterRepository->forget($masterName);
        }

        $this->newLine();

        // Always return success (terminate is best-effort)
        return Command::SUCCESS;
    }
}
