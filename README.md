# MQTT Broadcast for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/enzolarosa/mqtt-broadcast.svg?style=flat-square)](https://packagist.org/packages/enzolarosa/mqtt-broadcast)
[![GitHub Tests Action Status](https://img.shields.io/github/workflow/status/enzolarosa/mqtt-broadcast/run-tests?label=tests)](https://github.com/enzolarosa/mqtt-broadcast/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/enzolarosa/mqtt-broadcast.svg?style=flat-square)](https://packagist.org/packages/enzolarosa/mqtt-broadcast)

**Production-ready MQTT integration for Laravel** with robust supervisor architecture, multi-broker support, and automatic reconnection handling.

Built using the **Laravel Horizon pattern** for reliable, long-running processes with graceful shutdown and monitoring capabilities.

## Features

- 🚀 **Horizon-Style Architecture** - Battle-tested supervisor pattern from Laravel Horizon
- 🔄 **Multiple Broker Support** - Connect to multiple MQTT brokers simultaneously
- 📡 **Pub/Sub Made Easy** - Publish and subscribe to MQTT topics with Laravel queues
- 🛡️ **Auto-Reconnection** - Exponential backoff with configurable retry limits
- 💪 **Graceful Shutdown** - Clean termination with SIGTERM signal handling
- 📊 **Database Logging** - Optional message logging to database
- 🔐 **TLS/SSL Support** - Secure connections with certificate validation
- ⚡ **Queue Integration** - Async message publishing via Laravel queues
- 🎯 **Type-Safe** - Full PHP 8.1+ type declarations

## 📊 Real-Time Dashboard

MQTT Broadcast includes a **beautiful real-time monitoring dashboard** built with React 19:

<!-- ![Dashboard Screenshot](docs/images/dashboard-preview.png) -->
> 💡 **Dashboard Preview:** Add a screenshot to `docs/images/dashboard-preview.png` to display here

**Access:** `http://your-app.test/mqtt-broadcast`

**Features:**
- 🖥️ **Connections** - The last hour of every connection on one time axis, and when it stopped
- 📈 **Busiest Topics** - The topics with the most messages in the last 24 hours
- 📝 **Messages** - Received and published messages, filtered by connection, topic, direction and time (needs `MQTT_LOG_ENABLE=true`)
- ⚠️ **Failed Messages** - Retry or delete messages that could not be published
- 💾 **Servers and Processes** - Uptime and memory of every process, and pending jobs
- 📱 **Phones and Dark Mode** - Every action works on a small screen, in both themes

### Dashboard Authentication

**Local development:** Dashboard is always accessible (no authentication required).

**Production:** Configure access control in `app/Providers/MqttBroadcastServiceProvider.php`:

```php
// app/Providers/MqttBroadcastServiceProvider.php

protected function registerGate(): void
{
    Gate::define('viewMqttBroadcast', function ($user) {
        return in_array($user->email, [
            'admin@example.com',
            'devops@example.com',
        ]);
    });

    // Or check by role
    // Gate::define('viewMqttBroadcast', function ($user) {
    //     return $user->hasRole('admin');
    // });
}
```

> **Note:** The `MqttBroadcastServiceProvider` is published when you run `php artisan mqtt-broadcast:install`.

**Customize dashboard path:**

```env
MQTT_BROADCAST_PATH=my-mqtt-monitor
```

Access at: `http://your-app.test/my-mqtt-monitor`

## Architecture

Like Laravel Horizon, one command starts and watches the processes that do the work:

```
php artisan mqtt-broadcast (MasterSupervisor)
    ├── process for connection "default" (BrokerSupervisor)
    ├── process for connection "sensors" (BrokerSupervisor)
    └── process for connection "sensors" (BrokerSupervisor)
```

- **MasterSupervisor**: Starts the processes, starts them again when they stop, handles signals
- **BrokerSupervisor**: Listens to one MQTT connection with auto-reconnection
- **MqttClientFactory**: Creates configured MQTT clients with auth/TLS support

For detailed architecture documentation, see [ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Requirements

- PHP 8.3 or higher
- Laravel 11.x (Laravel 9.x and 10.x also supported)
- MQTT Broker (e.g., Mosquitto, HiveMQ, AWS IoT Core)

## Quick Start

Get up and running in 2 minutes:

**1. Install the package:**

```bash
composer require enzolarosa/mqtt-broadcast
```

**2. Install the package resources:**

```bash
php artisan mqtt-broadcast:install
```

This will:
- Publish the configuration file to `config/mqtt-broadcast.php`
- Publish the service provider to `app/Providers/MqttBroadcastServiceProvider.php`
- Publish dashboard assets to `public/vendor/mqtt-broadcast/`
- Register the service provider in your application

**3. Run migrations:**

```bash
php artisan migrate
```

**4. Configure your MQTT broker in `.env`:**

```env
MQTT_HOST=127.0.0.1
MQTT_PORT=1883

# Optional: if your broker requires authentication
MQTT_USERNAME=your_username
MQTT_PASSWORD=your_password
```

**5. Authorize dashboard access (production only):**

Edit `app/Providers/MqttBroadcastServiceProvider.php` to control who can access the dashboard:

```php
protected function registerGate(): void
{
    Gate::define('viewMqttBroadcast', function ($user) {
        return in_array($user->email, [
            'admin@example.com',
        ]);
    });
}
```

**6. Start the subscriber:**

```bash
php artisan mqtt-broadcast
```

**7. Listen to messages in your code:**

```php
// app/Providers/EventServiceProvider.php or routes/console.php

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use Illuminate\Support\Facades\Event;

Event::listen(MqttMessageReceived::class, function ($event) {
    logger()->info('MQTT Message:', [
        'topic' => $event->topic,
        'message' => $event->message,
        'broker' => $event->broker,
    ]);
});
```

**8. View the dashboard:**

Open `http://your-app.test/mqtt-broadcast` to see real-time monitoring!

---

## Complete Examples

### IoT Temperature Monitoring System

Learn how to build a complete IoT system with MQTT in 15 minutes:

**[View Complete Example →](examples/iot-temperature-monitor/README.md)**

This end-to-end guide shows you how to:
- Connect ESP32/Arduino sensors to your Laravel app
- Store temperature readings in database
- Create real-time dashboards
- Send email alerts on threshold violations
- Deploy to production with Supervisor

**Includes:**
- Laravel event listeners and API endpoints
- ESP32 Arduino sketch with WiFi and MQTT
- Testing and deployment instructions
- Troubleshooting guide

---

## Configuration

The config file has been simplified into clear sections:

### Quick Start Section (Required)

```php
// config/mqtt-broadcast.php

'connections' => [
    'default' => [
        'host' => env('MQTT_HOST', '127.0.0.1'),
        'port' => env('MQTT_PORT', 1883),
        'username' => env('MQTT_USERNAME'),  // Optional
        'password' => env('MQTT_PASSWORD'),  // Optional
        'prefix' => env('MQTT_PREFIX', ''),  // Optional
    ],
],
```

That's it! Everything else has sensible defaults.

### Environment-Specific Brokers

The package automatically selects which brokers to use based on your `APP_ENV`:

```php
'environments' => [
    'local' => ['default'],
    'staging' => ['default'],
    'production' => ['default', 'backup'],
],
```

**How it works:**
- By default, uses the environment from `config('app.env')` (your `APP_ENV`)
- If `local`: Connects to brokers listed in `'local'` array
- If `production`: Connects to brokers listed in `'production'` array
- Override with command flag: `php artisan mqtt-broadcast --environment=staging`

**Example:**
```bash
# Use APP_ENV (automatic)
php artisan mqtt-broadcast

# Force production brokers (even in local)
php artisan mqtt-broadcast --environment=production
```

**Adding new environments:**
```php
'environments' => [
    'local' => ['default'],
    'staging' => ['staging-broker'],
    'production' => ['default', 'backup'],
    'testing' => ['test-broker'],  // Add your custom environment
],
```

If your `APP_ENV` is not listed (e.g., `APP_ENV=development`), the supervisor will throw an error. Add it to the config or use the `--environment` flag.

### Multiple Brokers

Configure multiple connections for redundancy:

```php
'connections' => [
    'primary' => [
        'host' => env('MQTT_PRIMARY_HOST', 'mqtt.example.com'),
        'port' => env('MQTT_PRIMARY_PORT', 8883),
        'username' => env('MQTT_PRIMARY_USERNAME'),
        'password' => env('MQTT_PRIMARY_PASSWORD'),
        'use_tls' => true,
    ],
    'backup' => [
        'host' => env('MQTT_BACKUP_HOST', 'mqtt-backup.example.com'),
        'port' => env('MQTT_BACKUP_PORT', 8883),
        'username' => env('MQTT_BACKUP_USERNAME'),
        'password' => env('MQTT_BACKUP_PASSWORD'),
        'use_tls' => true,
    ],
],

'environments' => [
    'production' => ['primary', 'backup'],  // Both brokers in production
    'staging' => ['primary'],               // Only primary in staging
    'local' => ['default'],                 // Local broker for development
],
```

The supervisor will connect to ALL brokers defined for your environment.

## Usage

### Starting the Subscriber

Start the MQTT subscriber daemon:

```bash
# Use default environment (from APP_ENV)
php artisan mqtt-broadcast

# Specify environment explicitly
php artisan mqtt-broadcast --environment=production

# The command will:
# ✓ Connect to all brokers configured for the environment
# ✓ Subscribe to topics with prefix (if configured)
# ✓ Dispatch Laravel events for received messages
# ✓ Handle reconnection automatically
# ✓ Respond to SIGTERM for graceful shutdown
```

### Publishing Messages

#### Method 1: Using Facade (Async via Queue)

```php
use enzolarosa\MqttBroadcast\Facades\MqttBroadcast;

// Simple publish
MqttBroadcast::publish('sensors/temperature', '25.5');

// Publish with custom broker
MqttBroadcast::publish('alerts/critical', 'High temperature!', 'backup');

// Publish with custom QoS
MqttBroadcast::publish('important/data', $data, 'default', qos: 2);
```

#### Method 2: Using Job Directly

```php
use enzolarosa\MqttBroadcast\Jobs\MqttMessageJob;

MqttMessageJob::dispatch(
    topic: 'home/livingroom/temperature',
    message: json_encode(['value' => 22.5, 'unit' => 'celsius']),
    broker: 'default',
    qos: 1
);
```

#### Method 3: Synchronous Publish

```php
// Publish immediately (not queued)
MqttBroadcast::publishSync('urgent/alert', 'System down!');
```

### Receiving Messages

Listen to the `MqttMessageReceived` event:

```php
use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use Illuminate\Support\Facades\Event;

Event::listen(MqttMessageReceived::class, function ($event) {
    echo "Topic: {$event->topic}\n";
    echo "Message: {$event->message}\n";
    echo "Broker: {$event->broker}\n";

    // Your business logic here
    if ($event->topic === 'sensors/temperature') {
        $data = json_decode($event->message, true);
        // Store to database, trigger actions, etc.
    }
});
```

Or create a dedicated listener:

```bash
php artisan make:listener HandleMqttMessage
```

```php
namespace App\Listeners;

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;

class HandleMqttMessage
{
    public function handle(MqttMessageReceived $event): void
    {
        match(true) {
            str_starts_with($event->topic, 'sensors/') => $this->handleSensor($event),
            str_starts_with($event->topic, 'alerts/') => $this->handleAlert($event),
            default => logger()->info('Unknown MQTT topic', ['topic' => $event->topic]),
        };
    }

    private function handleSensor(MqttMessageReceived $event): void
    {
        // Handle sensor data
    }

    private function handleAlert(MqttMessageReceived $event): void
    {
        // Handle alert
    }
}
```

Register in `EventServiceProvider`:

```php
protected $listen = [
    MqttMessageReceived::class => [
        HandleMqttMessage::class,
    ],
];
```

### Managing the Process

#### Stop Gracefully

```bash
# Terminate all brokers on this machine
php artisan mqtt-broadcast:terminate

# Restart the processes of one connection
php artisan mqtt-broadcast:terminate default
```

#### Process Management

Use a process manager like **Supervisor** for production:

```ini
[program:mqtt-broadcast]
process_name=%(program_name)s
command=php /path/to/artisan mqtt-broadcast --environment=production
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/path/to/storage/logs/mqtt-broadcast.log
stopwaitsecs=60
```

Or use **systemd**:

```ini
[Unit]
Description=MQTT Broadcast Worker
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/myapp
ExecStart=/usr/bin/php artisan mqtt-broadcast --environment=production
Restart=always
RestartSec=5s

[Install]
WantedBy=multi-user.target
```

## Advanced Usage

### Topic Prefixes

Automatically prefix all topics:

```php
'connections' => [
    'default' => [
        'prefix' => 'myapp/production/',
    ],
],
```

```php
// Publishes to: myapp/production/sensors/temp
MqttBroadcast::publish('sensors/temp', '25.5');
```

### QoS Levels

```php
// QoS 0: At most once (fire and forget)
MqttBroadcast::publish('logs/info', 'message', qos: 0);

// QoS 1: At least once (acknowledged delivery)
MqttBroadcast::publish('sensors/data', 'message', qos: 1);

// QoS 2: Exactly once (guaranteed delivery)
MqttBroadcast::publish('financial/transaction', 'message', qos: 2);
```

### When the Queue Is Down

A received message is confirmed to the broker only after your queued listeners are in the queue. While the queue cannot be reached, the messages wait in the process and are handed over once it is back. If the process stops before that, the broker sends QoS 1 and 2 messages again, provided that:

- the connection has a fixed `clientId`, `clean_session` is off, and it does not share its messages between processes or servers
- both the device and the connection use QoS 1 or 2

Some things to know:

- A message can arrive twice, for example when the process stops right after it reached the queue. Listeners should cope with that.
- The broker limits how many messages it keeps for you. Mosquitto drops them above 1,000 (`max_queued_messages`).
- Up to 10 MB of QoS 0 messages wait as well, but they are lost when the process stops.
- An exception from a listener that does not use the queue is reported, and its message is not handled again. Use `ShouldQueue` for messages that must not get lost.

### Retained Messages

```php
'connections' => [
    'default' => [
        'retain' => true, // Last message persists on broker
    ],
],
```

### Message Logging

Enable database logging:

```php
'logs' => [
    'enable' => true,
    'connection' => null, // default connection
    'table' => 'mqtt_loggers',
],
```

The log contains the messages that your application receives and those that it publishes (`published` is `true`). A message that you publish on a connection that you also listen to is stored twice: once when it is sent, once when the broker delivers it.

Messages are deleted after 24 hours and failed messages after 7 days. Change this with `MQTT_TRIM_MESSAGES` and `MQTT_TRIM_FAILED`, in hours. `0` keeps them forever.

In the dashboard you can follow a topic to see its latest message on the first page, and hide topics that only add noise, also with a filter such as `devices/+/heartbeat`. Both apply to every user, and hidden topics are still received and stored.

The dashboard counts messages without the log. The counts are deleted after 8 days (`MQTT_TRIM_COUNTS`).

Query logged messages:

```php
use enzolarosa\MqttBroadcast\Models\MqttLogger;

$recentMessages = MqttLogger::latest()->limit(100)->get();
$sensorData = MqttLogger::where('topic', 'like', 'sensors/%')->get();
$sentMessages = MqttLogger::where('published', true)->latest()->get();
```

## Scaling

One process per connection is enough for most applications. When it cannot keep up, start more of them, or run the command on several servers:

```php
'connections' => [
    'default' => [
        'processes' => 4,  // MQTT_PROCESSES: processes on each server
        'shared' => true,  // MQTT_SHARED: servers share the messages
    ],
],
```

| | One server | Several servers |
|---|---|---|
| `processes` 1 | Receives every message | Each server receives every message |
| `processes` 4 | The 4 processes share the messages | Each server receives every message, shared by its 4 processes |
| `processes` 4, `shared` true | The 4 processes share the messages | All processes of all servers share the messages |

With one process on several servers and without `shared`, give each server its own `clientId`, because a broker disconnects the first client when a second one uses the same ID.

Sharing uses the shared subscriptions of your broker (`$share/...`), which Mosquitto, EMQX, HiveMQ and AWS IoT Core support. It changes what you can expect:

- Messages can be handled out of order.
- Messages that are sent while no process is connected are lost. A process that is killed can lose the messages it was handling.
- Retained messages are not sent when a process connects.

The group is named after `app.name`, `app.env` and the connection. Two applications with the same name on one broker would take each other's messages, so set `shared` to a name of your own there, such as `'shared' => 'billing'`.

Slow listeners block a process. Extend `MqttListener` or implement `ShouldQueue` so that the queue does the work, and add processes only when receiving itself is too slow. The dashboard shows every server and process under its connection.

## Operating

```bash
php artisan mqtt-broadcast:status    # exit code 0 running, 1 paused, 2 not running
php artisan mqtt-broadcast:pause     # disconnect from the brokers, keep the process
php artisan mqtt-broadcast:continue  # connect again

php artisan mqtt-broadcast:pause backup     # pause one connection on every server
php artisan mqtt-broadcast:continue backup
```

Without a connection, `pause` and `continue` act on the supervisor of the machine where you run them. With one they act on every server, also after a restart, and you can do the same in the dashboard. A paused connection can still publish. The broker keeps the messages that arrive during a pause only if the connection has a fixed `clientId`, `clean_session` is off and both sides use QoS 1 or 2. Other messages are lost.

### Alerts

```env
MQTT_ALERT_MAIL=ops@example.com,oncall@example.com
MQTT_ALERT_SLACK=https://hooks.slack.com/services/...
```

You get one message when a problem starts, and one when a connection or topic is back:

- **Lost connection**: no heartbeat for two minutes, or no process.
- **Failed messages**: messages that could not be published. The next alert comes after 15 minutes without a failure.
- **Silent topic**: no message for the minutes that you set in `config/mqtt-broadcast.php`. This works without the message log.

```php
'alerts' => [
    'silent' => [
        'default' => ['machines/+/status' => 5], // connection => [full topic => minutes]
    ],
],
```

A wildcard watches every topic that matches it, from its first message on. Restart `mqtt-broadcast` after you change the list.

The check runs every minute in [Laravel's scheduler](https://laravel.com/docs/scheduling#running-the-scheduler), so the scheduler has to run. A problem must last for a minute, so a short restart does not cause an alert. Send a test with `php artisan mqtt-broadcast:alert --test`.

For other channels, such as SMS or WhatsApp, listen to `enzolarosa\MqttBroadcast\Events\AlertTriggered`. It has a list of `problems` and a list of `recovered` sentences.

An alert cannot be sent when the whole server or its scheduler is down. An uptime monitor covers that:

Point your uptime monitor to `/mqtt-broadcast/api/health`. It answers 200, or 503 when a connection is down, and needs no login. Details are only shown to users who can open the dashboard.

## Testing

Run the test suite:

```bash
composer test
```

Run specific test suites:

```bash
# Unit tests only
vendor/bin/pest tests/Unit

# Integration tests (some require real MQTT broker)
vendor/bin/pest tests/Integration
```

For testing limitations and manual testing guide, see [docs/TESTING_LIMITATIONS.md](docs/TESTING_LIMITATIONS.md).

## Upgrading

### From 2.x to 3.0

Version 3.0 introduces breaking changes. See [UPGRADE.md](UPGRADE.md) for detailed migration guide.

**Key changes:**
- Model renamed: `Brokers` → `BrokerProcess`
- Service class deprecated (use new architecture)
- Command usage updated (`--environment` flag)

## Troubleshooting

### ❌ "Connection refused" or "Broker unreachable"

**Problem:** Cannot connect to MQTT broker.

**Solutions:**

1. **Check broker is running:**
```bash
# Test with mosquitto_sub
mosquitto_sub -h 127.0.0.1 -p 1883 -t '#' -v

# Or check if port is open
nc -zv 127.0.0.1 1883
```

2. **Check firewall:**
```bash
# Allow MQTT port
sudo ufw allow 1883
```

3. **Verify .env configuration:**
```env
MQTT_HOST=127.0.0.1  # Not 'localhost' if broker requires IP
MQTT_PORT=1883
```

### ❌ "Authentication failed"

**Problem:** Broker requires credentials but authentication fails.

**Solutions:**

1. **Check credentials in .env:**
```env
MQTT_USERNAME=your_username
MQTT_PASSWORD=your_password
```

2. **Verify broker ACL** (if using Mosquitto):
```bash
# Check mosquitto.conf
cat /etc/mosquitto/mosquitto.conf | grep -A 5 "allow_anonymous"

# Should be:
allow_anonymous false
password_file /etc/mosquitto/passwd
```

3. **Test credentials manually:**
```bash
mosquitto_sub -h 127.0.0.1 -p 1883 -u your_username -P your_password -t '#'
```

### ❌ "Address already in use" or Process won't start

**Problem:** Another process is using the required port or database.

**Solutions:**

1. **Check if supervisor is already running:**
```bash
php artisan mqtt-broadcast:terminate --dry-run
```

2. **Kill existing processes:**
```bash
php artisan mqtt-broadcast:terminate
```

3. **Find process using port:**
```bash
lsof -i :1883
# or
netstat -tulpn | grep 1883
```

### ❌ Messages not being received

**Problem:** Supervisor running but no messages appear.

**Solutions:**

1. **Check subscription:**
```bash
# View supervisor output for subscription confirmation
# You should see: "✓ Subscribed to topic: # (QoS: 0)"
```

2. **Verify topic prefix:**
```php
// config/mqtt-broadcast.php
'prefix' => 'myapp/',

// If prefix is set, messages to 'sensors/temp'
// must be published to 'myapp/sensors/temp'
```

3. **Check event listener is registered:**
```php
// Make sure your listener is in EventServiceProvider
use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;

protected $listen = [
    MqttMessageReceived::class => [
        YourListener::class,
    ],
];
```

4. **Test publishing manually:**
```bash
mosquitto_pub -h 127.0.0.1 -p 1883 -t "test/topic" -m "Hello World"
```

### ❌ "No processes found" when terminating

**Problem:** `mqtt-broadcast:terminate` says no processes found.

**Solutions:**

Check database for stale records:
```bash
php artisan tinker
>>> \enzolarosa\MqttBroadcast\Models\BrokerProcess::all();
>>> \enzolarosa\MqttBroadcast\Models\BrokerProcess::truncate(); // Clear stale
```

### ❌ Memory issues or crashes

**Problem:** Supervisor crashes or uses too much memory.

**Solutions:**

1. **Monitor memory via dashboard:**
   - Go to `http://your-app.test/mqtt-broadcast`
   - Open the list of servers under a connection to see the memory of each process

2. **Adjust memory limit:**
```php
// config/mqtt-broadcast.php
'memory' => [
    'threshold_mb' => 256,  // Increase from 128MB default
    'auto_restart' => true,
],
```

3. **Enable auto-restart:**
   - Already enabled by default
   - Only the process above the limit is replaced

### 📚 More Help

- **Dashboard:** Check `http://your-app.test/mqtt-broadcast` for real-time diagnostics
- **Logs:** Check `storage/logs/laravel.log` for detailed error messages
- **GitHub Issues:** [Report a bug](https://github.com/enzolarosa/mqtt-broadcast/issues)
- **Testing:** Run tests locally with `./test.sh` (see [tests/README.md](tests/README.md))

## Testing

The package includes 356 tests (327 unit + 29 integration tests).

### Quick Testing

```bash
# Run unit tests (no external dependencies)
composer test

# Or use the helper script
./test.sh unit
```

### Integration Tests with Real Broker

Integration tests require a real MQTT broker (Mosquitto).

**Start test environment:**

```bash
./test.sh start  # Starts Mosquitto + Redis via Docker
```

**Run all tests:**

```bash
./test.sh all
```

**Run only integration tests:**

```bash
./test.sh integration
```

**Stop test environment:**

```bash
./test.sh stop
```

### Helper Script Commands

```bash
./test.sh start       # Start Mosquitto and Redis
./test.sh stop        # Stop services
./test.sh status      # Check if services are running
./test.sh unit        # Run unit tests only
./test.sh integration # Run integration tests only
./test.sh all         # Run all tests with broker
./test.sh clean       # Stop and clean volumes
```

### CI/CD

Integration tests run automatically on GitHub Actions with Mosquitto service container.

For more details, see [tests/README.md](tests/README.md).

## FAQ

### How to install MQTT in Laravel?

Install via Composer:
```bash
composer require enzolarosa/mqtt-broadcast
php artisan migrate
```

Then configure your broker in `.env`:
```env
MQTT_HOST=127.0.0.1
MQTT_PORT=1883
```

Start the subscriber:
```bash
php artisan mqtt-broadcast
```

See [Quick Start](#quick-start) for complete installation guide.

### What is the best Laravel MQTT package?

MQTT Broadcast is a production-ready Laravel package using the proven **Laravel Horizon supervisor pattern**. It provides:

- ✅ Automatic reconnection with exponential backoff
- ✅ Multiple broker support for redundancy
- ✅ Real-time monitoring dashboard
- ✅ Graceful shutdown and signal handling
- ✅ Memory management and auto-restart
- ✅ 356 tests (327 unit + 29 integration)
- ✅ Battle-tested in production environments

### How to connect ESP32 to Laravel?

1. **Laravel side:** Install MQTT Broadcast and start subscriber
2. **ESP32 side:** Use PubSubClient library to publish messages

Complete tutorial: [IoT Temperature Monitoring Example](examples/iot-temperature-monitor/README.md)

Quick ESP32 code:
```cpp
#include <WiFi.h>
#include <PubSubClient.h>

WiFiClient espClient;
PubSubClient client(espClient);

void setup() {
  WiFi.begin("SSID", "password");
  client.setServer("192.168.1.100", 1883);
}

void loop() {
  client.publish("sensors/temp", "25.5");
  delay(5000);
}
```

### How to use MQTT with Laravel IoT projects?

MQTT Broadcast is perfect for IoT projects:

**Supported devices:**
- ESP32, ESP8266
- Arduino with WiFi/Ethernet
- Raspberry Pi
- Industrial PLCs
- Smart home devices

**Common use cases:**
- Temperature/humidity monitoring
- Industrial automation (Industry 4.0)
- Smart home control
- Fleet tracking
- Environmental sensors

See [examples/iot-temperature-monitor](examples/iot-temperature-monitor/) for a complete working example.

### How does Laravel MQTT Broadcast compare to other packages?

| Feature | MQTT Broadcast | Other Packages |
|---------|---------------|----------------|
| Supervisor Architecture | ✅ Horizon-style | ❌ Simple loops |
| Auto-reconnection | ✅ Exponential backoff | ⚠️ Basic retry |
| Multiple Brokers | ✅ Simultaneous | ❌ Single only |
| Graceful Shutdown | ✅ SIGTERM handling | ❌ Force kill |
| Memory Management | ✅ Auto-restart | ❌ Manual restart |
| Real-time Dashboard | ✅ React 19 | ❌ No dashboard |
| Tests | ✅ 356 tests | ⚠️ Limited |

### How to deploy Laravel MQTT to production?

Use Supervisor to keep the subscriber running:

```ini
[program:mqtt-broadcast]
command=php /var/www/html/artisan mqtt-broadcast
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=/var/www/html/storage/logs/mqtt-broadcast.log
```

Reload Supervisor:
```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start mqtt-broadcast
```

See [Production Deployment Guide](#production-deployment) for complete instructions.

### Can I use multiple MQTT brokers?

Yes! Configure multiple brokers for redundancy:

```php
'connections' => [
    'primary' => [
        'host' => 'mqtt-primary.example.com',
        'port' => 8883,
        'use_tls' => true,
    ],
    'backup' => [
        'host' => 'mqtt-backup.example.com',
        'port' => 8883,
        'use_tls' => true,
    ],
],

'environments' => [
    'production' => ['primary', 'backup'],
],
```

The supervisor will connect to both brokers simultaneously.

### How to secure MQTT with TLS/SSL?

Enable TLS in configuration:

```php
'connections' => [
    'secure' => [
        'host' => 'mqtt.example.com',
        'port' => 8883,
        'use_tls' => true,
        'username' => 'user',
        'password' => 'secure_password',
    ],
],
```

Or in `.env`:
```env
MQTT_HOST=mqtt.example.com
MQTT_PORT=8883
MQTT_USE_TLS=true
MQTT_USERNAME=user
MQTT_PASSWORD=secure_password
```

### What MQTT brokers are supported?

All standard MQTT brokers are supported:

**Self-hosted:**
- Mosquitto (recommended)
- EMQX
- VerneMQ
- HiveMQ Community Edition

**Cloud services:**
- AWS IoT Core
- Azure IoT Hub
- HiveMQ Cloud
- CloudMQTT

**Requirements:**
- MQTT 3.1.1 protocol
- Standard ports (1883 for plain, 8883 for TLS)

### How to handle high-volume MQTT messages?

For high-volume systems:

1. **Increase memory limit:**
```php
'memory' => [
    'threshold_mb' => 512,
    'gc_interval' => 500,
],
```

2. **Use dedicated queues:**
```env
MQTT_JOB_QUEUE=mqtt-high-volume
MQTT_LISTENER_QUEUE=mqtt-processing
```

3. **Run more queue workers** for these queues, and more processes per connection: see [Scaling](#scaling).

4. **Disable logging** if not needed:
```env
MQTT_LOG_ENABLE=false
```

### Does it work with Laravel 9/10/11?

Yes! MQTT Broadcast supports:

- ✅ Laravel 11.x (latest)
- ✅ Laravel 10.x
- ✅ Laravel 9.x
- ✅ PHP 8.1, 8.2, 8.3

### How to monitor MQTT connections?

Use the built-in dashboard:

1. Access: `http://your-app.test/mqtt-broadcast`
2. View real-time metrics:
   - Messages per minute/hour/day
   - Broker connection status
   - Memory usage
   - Queue pending jobs
   - Recent messages log

Configure authentication in production:
```php
Gate::define('viewMqttBroadcast', fn($user) => $user->isAdmin());
```

### More questions?

- 📖 [Read Full Documentation](https://github.com/enzolarosa/mqtt-broadcast)
- 💬 [Ask in Discussions](https://github.com/enzolarosa/mqtt-broadcast/discussions)
- 🐛 [Report an Issue](https://github.com/enzolarosa/mqtt-broadcast/issues)

## Documentation

### 📚 Comprehensive Guides

**Getting Started:**
- [Getting Started Guide](https://docs.tennilab.com/s/mqtt-broadcast) - Complete installation and setup

**🇮🇹 Guide in Italiano:**
- [Guida Rapida](https://docs.tennilab.com/s/mqtt-broadcast) - Installazione e setup completo

### 📖 GitHub Documentation

- [Architecture Guide](docs/ARCHITECTURE.md) - Detailed architecture explanation
- [Testing Guide](tests/README.md) - Complete testing documentation
- [Upgrade Guide](UPGRADE.md) - Migration between major versions
- [Changelog](CHANGELOG.md) - Version history
- [Testing Limitations](docs/TESTING_LIMITATIONS.md) - Test coverage details
- [Horizon Pattern Analysis](docs/HORIZON_PATTERN_ANALYSIS.md) - Design decisions
- [GitHub Wiki](https://github.com/enzolarosa/mqtt-broadcast/wiki) - Community documentation

## Contributing

Please see [CONTRIBUTING](https://github.com/spatie/.github/blob/main/CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Vincenzo La Rosa](https://github.com/enzolarosa)
- [All Contributors](../../contributors)

Inspired by [Laravel Horizon](https://laravel.com/docs/horizon) architecture.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
