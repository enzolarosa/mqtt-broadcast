<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mqtt_topics', function (Blueprint $table) {
            $table->id();
            $table->string('connection');
            $table->string('topic');
            $table->dateTime('last_message_at');

            $table->unique(['connection', 'topic']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mqtt_topics');
    }
};
