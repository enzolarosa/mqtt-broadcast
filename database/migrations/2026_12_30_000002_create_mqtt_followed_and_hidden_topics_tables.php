<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mqtt_followed_topics', function (Blueprint $table) {
            $table->id();
            $table->string('connection');
            $table->string('topic');

            $table->unique(['connection', 'topic']);
        });

        Schema::create('mqtt_hidden_topics', function (Blueprint $table) {
            $table->string('filter')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mqtt_followed_topics');
        Schema::dropIfExists('mqtt_hidden_topics');
    }
};
