<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mqtt_paused_connections', function (Blueprint $table) {
            $table->string('connection')->primary();
            $table->dateTime('paused_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mqtt_paused_connections');
    }
};
