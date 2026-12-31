<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Tests\Helpers;

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedListener implements ShouldQueue
{
    public function handle(MqttMessageReceived $event): void {}
}
