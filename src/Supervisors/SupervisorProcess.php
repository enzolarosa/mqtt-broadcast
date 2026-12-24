<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Supervisors;

use Closure;
use enzolarosa\MqttBroadcast\Contracts\Pausable;
use enzolarosa\MqttBroadcast\Contracts\Terminable;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;

/**
 * A child process that runs one BrokerSupervisor, started again whenever it exits.
 */
class SupervisorProcess implements Pausable, Terminable
{
    protected const MAX_DELAY = 60;

    /**
     * A process that ran for this many seconds did not fail at its start.
     */
    protected const STABLE_AFTER = 30;

    /** @var resource|null */
    protected $process = null;

    protected bool $working = true;

    protected float $startedAt = 0;

    protected float $startAt = 0;

    protected int $delay = 0;

    /**
     * @param  list<string>  $command
     */
    public function __construct(
        protected string $name,
        protected string $connection,
        protected array $command,
        protected BrokerRepository $repository,
        protected ?Closure $output = null
    ) {}

    /**
     * Start the process, or start it again after it exited.
     */
    public function monitor(): void
    {
        if ($this->process !== null) {
            $status = proc_get_status($this->process);

            if ($status['running']) {
                return;
            }

            $this->exited($status['exitcode']);
        }

        if ($this->working && microtime(true) >= $this->startAt) {
            $this->start();
        }
    }

    public function pause(): void
    {
        $this->working = false;
        $this->signal(SIGUSR2);
    }

    public function continue(): void
    {
        $this->working = true;
        $this->signal(SIGCONT);
    }

    /**
     * Ask the process to stop, without waiting for it.
     */
    public function terminate(int $status = 0): void
    {
        $this->working = false;
        $this->signal(SIGTERM);
    }

    /**
     * Wait until the process has stopped, and kill it at the deadline.
     */
    public function waitUntilStopped(float $deadline): void
    {
        while ($this->pid() !== null && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $this->signal(SIGKILL);
        $this->repository->delete($this->name);
    }

    public function pid(): ?int
    {
        $status = $this->process === null ? null : proc_get_status($this->process);

        return $status !== null && $status['running'] ? $status['pid'] : null;
    }

    protected function start(): void
    {
        // A process that was killed leaves its record behind
        $this->repository->delete($this->name);

        // The process writes to the same console: reading its output here would slow it down
        $this->process = proc_open($this->command, [1 => STDOUT, 2 => STDERR], $pipes) ?: null;
        $this->startedAt = microtime(true);
    }

    protected function exited(int $exitCode): void
    {
        $this->process = null;
        $this->delay = microtime(true) - $this->startedAt >= self::STABLE_AFTER ? 0 : min(self::MAX_DELAY, max(1, $this->delay * 2));
        $this->startAt = microtime(true) + $this->delay;

        if ($this->output && $this->working) {
            ($this->output)('error', "[{$this->connection}] The process exited with code {$exitCode}. Starting it again in {$this->delay} s.");
        }
    }

    protected function signal(int $signal): void
    {
        if ($pid = $this->pid()) {
            posix_kill($pid, $signal);
        }
    }
}
