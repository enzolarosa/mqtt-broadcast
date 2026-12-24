<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mqtt_brokers', function (Blueprint $table) {
            $table->float('memory_mb')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mqtt_brokers', function (Blueprint $table) {
            $table->dropColumn('memory_mb');
        });
    }
};
