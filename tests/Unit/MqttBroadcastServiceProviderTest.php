<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use enzolarosa\MqttBroadcast\MqttBroadcastServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('messages are logged once when the application also registers the published provider', function () {
    // The published App\Providers\MqttBroadcastServiceProvider extends the package provider
    $this->app->register(new class($this->app) extends MqttBroadcastServiceProvider {});

    event(new MqttMessageReceived('sensors/1', '{"temp":1}', 'default'));

    expect(MqttLogger::count())->toBe(1);
});
