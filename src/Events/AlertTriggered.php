<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Events;

use Illuminate\Foundation\Events\Dispatchable;

class AlertTriggered
{
    use Dispatchable;

    /**
     * @param  list<string>  $problems  One sentence for every new problem
     * @param  list<string>  $recovered  One sentence for every problem that is over
     */
    public function __construct(
        public readonly array $problems,
        public readonly array $recovered = []
    ) {}
}
