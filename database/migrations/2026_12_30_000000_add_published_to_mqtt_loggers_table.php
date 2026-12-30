<?php

declare(strict_types=1);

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
            $table->boolean('published')->default(false);
            $table->index(['published', 'created_at'], 'mqtt_loggers_published_created_at_index');
        });
    }

    public function down(): void
    {
        $log = new MqttLogger;
        Schema::connection($log->getConnectionName())->table($log->getTable(), function (Blueprint $table) {
            $table->dropIndex('mqtt_loggers_published_created_at_index');
            $table->dropColumn('published');
        });
    }
};
