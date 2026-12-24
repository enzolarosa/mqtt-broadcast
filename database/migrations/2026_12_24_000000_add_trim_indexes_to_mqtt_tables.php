<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Models\MqttLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $log = new MqttLogger;
        Schema::connection($log->getConnectionName())->table($log->getTable(), function (Blueprint $table) {
            $table->index('created_at', 'mqtt_loggers_created_at_index');
            $table->index(['broker', 'created_at'], 'mqtt_loggers_broker_created_at_index');
        });

        $failed = new FailedMqttJob;
        Schema::connection($failed->getConnectionName())->table($failed->getTable(), function (Blueprint $table) {
            $table->index('failed_at', 'mqtt_failed_jobs_failed_at_index');
        });
    }

    public function down(): void
    {
        $log = new MqttLogger;
        Schema::connection($log->getConnectionName())->table($log->getTable(), function (Blueprint $table) {
            $table->dropIndex('mqtt_loggers_created_at_index');
            $table->dropIndex('mqtt_loggers_broker_created_at_index');
        });

        $failed = new FailedMqttJob;
        Schema::connection($failed->getConnectionName())->table($failed->getTable(), function (Blueprint $table) {
            $table->dropIndex('mqtt_failed_jobs_failed_at_index');
        });
    }
};
