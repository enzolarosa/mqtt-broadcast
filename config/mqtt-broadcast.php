<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | QUICK START - Minimal Configuration
    |--------------------------------------------------------------------------
    |
    | These are the ONLY settings you need to get started.
    | Everything else has sensible defaults.
    |
    | 1. Set your MQTT broker connection details
    | 2. Run: php artisan mqtt-broadcast
    | 3. Done!
    |
    */

    'connections' => [
        'default' => [
            // Required: Broker connection
            'host' => env('MQTT_HOST', '127.0.0.1'),
            'port' => env('MQTT_PORT', 1883),

            // Optional: Authentication (remove if not needed)
            'username' => env('MQTT_USERNAME'),
            'password' => env('MQTT_PASSWORD'),

            // Optional: Topic prefix for all messages
            'prefix' => env('MQTT_PREFIX', ''),

            // Optional: TLS/SSL encryption
            'use_tls' => env('MQTT_USE_TLS', false),

            // Optional: MQTT Client ID (auto-generated if not set)
            'clientId' => env('MQTT_CLIENT_ID'),

            // Optional: Number of processes. With more than one, the broker sends each
            // message to one of them, and messages can be handled out of order.
            'processes' => env('MQTT_PROCESSES', 1),

            // Optional: Share the messages between several servers as well. Without this,
            // every server receives every message. Messages sent while no process is
            // connected are lost. Needs a broker with shared subscriptions.
            'shared' => env('MQTT_SHARED', false),
        ],

        // Add more brokers for redundancy or multi-environment
        // 'backup' => [
        //     'host' => env('MQTT_BACKUP_HOST', 'mqtt-backup.example.com'),
        //     'port' => env('MQTT_BACKUP_PORT', 1883),
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Environment Configuration
    |--------------------------------------------------------------------------
    |
    | Define which brokers to use per environment.
    | Uses APP_ENV by default (local, staging, production).
    |
    */

    'environments' => [
        'production' => ['default'],
        'local' => ['default'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard & Monitoring
    |--------------------------------------------------------------------------
    |
    | Access the real-time dashboard at: /mqtt-broadcast
    |
    | In production, configure access via Gate:
    | Gate::define('viewMqttBroadcast', fn($user) => $user->isAdmin());
    |
    */

    'path' => env('MQTT_BROADCAST_PATH', 'mqtt-broadcast'),
    'domain' => env('MQTT_BROADCAST_DOMAIN', null),
    'middleware' => ['web', enzolarosa\MqttBroadcast\Http\Middleware\Authorize::class],

    /*
    |--------------------------------------------------------------------------
    | Message Logging
    |--------------------------------------------------------------------------
    |
    | Enable database logging to store all received and published MQTT messages.
    | Useful for debugging and message history.
    |
    */

    'logs' => [
        'enable' => env('MQTT_LOG_ENABLE', false),
        'queue' => env('MQTT_LOG_JOB_QUEUE', 'default'),
        'connection' => env('MQTT_LOG_CONNECTION'),
        'table' => env('MQTT_LOG_TABLE', 'mqtt_loggers'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Jobs (Dead Letter Queue)
    |--------------------------------------------------------------------------
    |
    | Stores MQTT publish jobs that failed after all retries are exhausted.
    | Accessible via the dashboard "Failed Jobs" tab with retry/delete actions.
    |
    */

    'failed_jobs' => [
        'connection' => env('MQTT_FAILED_JOBS_DB_CONNECTION'),
        'table' => env('MQTT_FAILED_JOBS_TABLE', 'mqtt_failed_jobs'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trimming
    |--------------------------------------------------------------------------
    |
    | Hours to keep the logged messages, the failed messages and the message
    | counts. A failed message is the only copy, so it is kept longer. Use 0 to
    | keep them forever.
    | The supervisor queues the removal every five minutes.
    |
    */

    'trim' => [
        'messages' => env('MQTT_TRIM_MESSAGES', 24),
        'failed' => env('MQTT_TRIM_FAILED', 168),
        'counts' => env('MQTT_TRIM_COUNTS', 192),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | Tells you when a connection is lost, when messages cannot be published and
    | when a topic goes silent. Laravel's scheduler has to run. Send a test with
    | "php artisan mqtt-broadcast:alert --test".
    |
    */

    'alerts' => [
        // One or more addresses, separated by commas
        'mail' => env('MQTT_ALERT_MAIL'),

        // The URL of an incoming webhook
        'slack' => env('MQTT_ALERT_SLACK'),

        // Minutes without a message, per connection and full topic. A wildcard
        // watches every topic that matches it and that had a message before.
        'silent' => [
            // 'default' => [
            //     'machines/+/status' => 5,
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | ADVANCED OPTIONS
    |--------------------------------------------------------------------------
    |
    | These options have optimized defaults.
    | Only modify if you know what you're doing.
    |
    */

    // MQTT Protocol Defaults
    'defaults' => [
        'connection' => [
            'qos' => 0,                    // Quality of Service (0, 1, or 2)
            'retain' => false,             // Retain messages on broker
            'clean_session' => false,      // Clean session flag
            'alive_interval' => 60,        // Keep-alive interval (seconds)
            'timeout' => 3,                // Connection timeout (seconds)
            'self_signed_allowed' => false, // Allow self-signed TLS certificates (insecure)

            // Reconnection behavior
            'max_retries' => env('MQTT_MAX_RETRIES', 20),
            'max_retry_delay' => env('MQTT_MAX_RETRY_DELAY', 60),
            'max_failure_duration' => env('MQTT_MAX_FAILURE_DURATION', 3600), // 1 hour
            'terminate_on_max_retries' => env('MQTT_TERMINATE_ON_MAX_RETRIES', false),
        ],
    ],

    // Memory Management
    'memory' => [
        'gc_interval' => env('MQTT_GC_INTERVAL', 100),
        'threshold_mb' => env('MQTT_MEMORY_THRESHOLD_MB', 128),
        'auto_restart' => env('MQTT_MEMORY_AUTO_RESTART', true),
        'restart_delay_seconds' => env('MQTT_RESTART_DELAY_SECONDS', 10),
    ],

    // Queue Configuration
    'queue' => [
        'name' => env('MQTT_JOB_QUEUE', 'default'),
        'listener' => env('MQTT_LISTENER_QUEUE', 'default'),
        'connection' => env('MQTT_JOB_CONNECTION', 'redis'),
    ],

    // Supervisor Configuration
    'master_supervisor' => [
        'name' => env('MQTT_MASTER_NAME', 'master'),
        'cache_ttl' => env('MQTT_MASTER_CACHE_TTL', 3600),
        'cache_driver' => env('MQTT_CACHE_DRIVER', 'redis'),
    ],

    'supervisor' => [
        'heartbeat_interval' => env('MQTT_HEARTBEAT_INTERVAL', 1),
    ],

    // Repository Settings
    'repository' => [
        'broker' => [
            'heartbeat_column' => 'last_heartbeat_at',
            'stale_threshold' => env('MQTT_STALE_THRESHOLD', 300),
        ],
    ],

    // Master Password (legacy, can be removed in future versions)
    'password' => env('MQTT_MASTER_PASS', Illuminate\Support\Str::random(32)),
];
