<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast;

trait EventMap
{
    /**
     * All the event / listener mappings.
     *
     * @var array<class-string, array<class-string>>
     */
    protected array $events = [
    ];
}
