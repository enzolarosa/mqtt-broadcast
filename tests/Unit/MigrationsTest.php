<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

test('the migrations run when the application already created mqtt_loggers', function () {
    Schema::dropAllTables();
    Schema::create('mqtt_loggers', function (Blueprint $table) {
        $table->id();
        $table->uuid('external_id')->unique();
        $table->string('broker')->default('remote')->index();
        $table->string('topic')->nullable();
        $table->longText('message')->nullable();
        $table->timestamps();
    });
    MqttLogger::create(['broker' => 'local', 'topic' => 'old', 'message' => '{}']);

    $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../../database/migrations'), '--realpath' => true])
        ->assertSuccessful();

    expect(MqttLogger::where('topic', 'old')->exists())->toBeTrue()
        ->and(Schema::hasTable('mqtt_message_counts'))->toBeTrue()
        ->and(Schema::hasIndex('mqtt_loggers', 'mqtt_loggers_broker_topic_created_at_index'))->toBeTrue();
});
