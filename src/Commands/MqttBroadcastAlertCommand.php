<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Commands;

use enzolarosa\MqttBroadcast\Support\AlertMonitor;
use Illuminate\Console\Command;

class MqttBroadcastAlertCommand extends Command
{
    protected $signature = 'mqtt-broadcast:alert {--test : Send a test alert}';

    protected $description = 'Send alerts about lost connections, failed messages and silent topics';

    public function handle(AlertMonitor $monitor): int
    {
        $this->option('test')
            ? $monitor->send(['This is a test alert.'])
            : $monitor->check();

        return Command::SUCCESS;
    }
}
