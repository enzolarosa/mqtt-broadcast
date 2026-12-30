<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Http\Controllers\HealthController;
use enzolarosa\MqttBroadcast\Http\Middleware\Authorize;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MQTT Broadcast Routes
|--------------------------------------------------------------------------
|
| These routes are automatically registered by the MqttBroadcastServiceProvider
| when the package is installed. The path prefix and middleware are configurable
| via config/mqtt-broadcast.php
|
| Default path: /mqtt-broadcast
| Default middleware: ['web', Authorize::class]
|
*/

Route::prefix('api')->group(function () {
    // Health check endpoint
    Route::get('/health', [HealthController::class, 'check'])
        ->withoutMiddleware(Authorize::class)
        ->name('mqtt-broadcast.health');

    // Dashboard statistics
    Route::get('/stats', [enzolarosa\MqttBroadcast\Http\Controllers\DashboardStatsController::class, 'index'])
        ->name('mqtt-broadcast.stats');

    // Connections with their supervisors, messages and failures
    Route::get('/connections', [enzolarosa\MqttBroadcast\Http\Controllers\ConnectionController::class, 'index'])
        ->name('mqtt-broadcast.connections.index');
    Route::post('/connections/{name}/pause', [enzolarosa\MqttBroadcast\Http\Controllers\ConnectionController::class, 'pause'])
        ->name('mqtt-broadcast.connections.pause');
    Route::post('/connections/{name}/continue', [enzolarosa\MqttBroadcast\Http\Controllers\ConnectionController::class, 'continue'])
        ->name('mqtt-broadcast.connections.continue');

    // Brokers management
    Route::get('/brokers', [enzolarosa\MqttBroadcast\Http\Controllers\BrokerController::class, 'index'])
        ->name('mqtt-broadcast.brokers.index');
    Route::get('/brokers/{id}', [enzolarosa\MqttBroadcast\Http\Controllers\BrokerController::class, 'show'])
        ->name('mqtt-broadcast.brokers.show');

    // Message logs (if logging enabled)
    Route::get('/messages', [enzolarosa\MqttBroadcast\Http\Controllers\MessageLogController::class, 'index'])
        ->name('mqtt-broadcast.messages.index');
    Route::get('/messages/{id}', [enzolarosa\MqttBroadcast\Http\Controllers\MessageLogController::class, 'show'])
        ->name('mqtt-broadcast.messages.show');
    Route::get('/topics', [enzolarosa\MqttBroadcast\Http\Controllers\MessageLogController::class, 'topics'])
        ->name('mqtt-broadcast.topics');

    // Followed and hidden topics. A topic contains slashes, so it is not part of the path
    Route::get('/followed-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'followed'])
        ->name('mqtt-broadcast.followed-topics.index');
    Route::post('/followed-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'follow'])
        ->name('mqtt-broadcast.followed-topics.store');
    Route::delete('/followed-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'unfollow'])
        ->name('mqtt-broadcast.followed-topics.destroy');
    Route::get('/hidden-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'hidden'])
        ->name('mqtt-broadcast.hidden-topics.index');
    Route::post('/hidden-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'hide'])
        ->name('mqtt-broadcast.hidden-topics.store');
    Route::delete('/hidden-topics', [enzolarosa\MqttBroadcast\Http\Controllers\TopicController::class, 'show'])
        ->name('mqtt-broadcast.hidden-topics.destroy');

    // Metrics for charts
    Route::get('/metrics/throughput', [enzolarosa\MqttBroadcast\Http\Controllers\MetricsController::class, 'throughput'])
        ->name('mqtt-broadcast.metrics.throughput');
    Route::get('/metrics/summary', [enzolarosa\MqttBroadcast\Http\Controllers\MetricsController::class, 'summary'])
        ->name('mqtt-broadcast.metrics.summary');

    // Failed jobs (DLQ)
    Route::get('/failed-jobs', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'index'])
        ->name('mqtt-broadcast.failed-jobs.index');
    Route::get('/failed-jobs/{id}', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'show'])
        ->name('mqtt-broadcast.failed-jobs.show');
    Route::post('/failed-jobs/retry-all', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'retryAll'])
        ->name('mqtt-broadcast.failed-jobs.retry-all');
    Route::post('/failed-jobs/{id}/retry', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'retry'])
        ->name('mqtt-broadcast.failed-jobs.retry');
    Route::delete('/failed-jobs', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'flush'])
        ->name('mqtt-broadcast.failed-jobs.flush');
    Route::delete('/failed-jobs/{id}', [enzolarosa\MqttBroadcast\Http\Controllers\FailedJobController::class, 'destroy'])
        ->name('mqtt-broadcast.failed-jobs.destroy');
});

// Dashboard UI (React SPA)
Route::get('/', function () {
    return view('mqtt-broadcast::dashboard');
})->name('mqtt-broadcast.dashboard');
