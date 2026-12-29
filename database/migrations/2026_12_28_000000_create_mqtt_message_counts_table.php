<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mqtt_message_counts', function (Blueprint $table) {
            $table->id();
            $table->string('connection');
            // Empty for the total of the connection, by minute. With a topic, by hour
            $table->string('topic')->default('');
            $table->dateTime('period')->index();
            $table->unsignedBigInteger('messages');
            $table->dateTime('last_message_at');

            $table->unique(['topic', 'period', 'connection']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mqtt_message_counts');
    }
};
