<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use enzolarosa\MqttBroadcast\Tests\Helpers\QueuedListener;
use enzolarosa\MqttBroadcast\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class)->in(__DIR__);
uses()->group('integration')->in('Integration');

afterEach(function () {
    Mockery::close();
});

function receivedMessages(int $secondsAgo, int $messages = 1, string $connection = 'default', string $topic = ''): void
{
    $time = now()->subSeconds($secondsAgo)->getTimestamp();

    app(MessageCountRepository::class)->add($connection, $time - $time % ($topic === '' ? 60 : 3600), [$topic => [$messages, $time]]);
}

/**
 * Put received messages into a queue that is down until its table exists.
 */
function queueTheMessages(): void
{
    config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]]);
    Schema::dropIfExists('jobs');
    Event::listen(MqttMessageReceived::class, QueuedListener::class);
}

function createJobsTable(): void
{
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
}

/**
 * @return list<string>
 */
function queuedMessages(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload) => unserialize(json_decode($payload)->data->command)->data[0]->message)
        ->all();
}
