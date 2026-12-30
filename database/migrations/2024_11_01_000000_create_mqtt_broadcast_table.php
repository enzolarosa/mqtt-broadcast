<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        $schema = Schema::connection(config('mqtt-broadcast.logs.connection'));
        $table = config('mqtt-broadcast.logs.table', 'mqtt_loggers');

        // Applications that used version 1 created this table themselves
        if ($schema->hasTable($table)) {
            return;
        }

        $schema->create($table, function (Blueprint $table) {
            $table->id();
            $table->uuid('external_id')->unique();

            $table->string('broker')->default('remote')->index();
            $table->string('topic')->nullable();
            $table->longText('message')->nullable();

            $table->timestamps();
        });
    }
};
