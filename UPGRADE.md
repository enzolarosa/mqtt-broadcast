# Upgrade Guide

This document outlines the breaking changes and upgrade steps between major versions.

## From 3.1.7 to 4.0

#### Every connection runs in its own process

`php artisan mqtt-broadcast` now starts one process per connection and starts it again when it stops. Start the command as before. Check these points:

- Every process loads the application, which takes roughly 30 to 80 MB of memory each.
- The limit `memory.threshold_mb` applies to each process. A process above it is replaced by a new one, without stopping the others.
- With `terminate_on_max_retries`, or after `max_failure_duration`, only the process of that connection stops, and it is started again. The command itself keeps running, so watch `/api/health` instead of the exit code.
- `mqtt-broadcast:terminate {connection}` restarts the processes of one connection. Without an argument it stops everything.
- If you use systemd, set `Restart=always`. `terminate` ends the command with exit code 0, and `on-failure` does not start it again.

#### Messages are logged without the queue

Received messages are saved in groups, directly by the process that received them. `logs.queue` is now only used to delete old records. If a process is killed, the messages of its last second can be missing from the log. The listener `enzolarosa\MqttBroadcast\Listeners\Logger` was removed: let the queue finish before you deploy, or its waiting jobs fail.

#### Published messages are logged too

With `MQTT_LOG_ENABLE=true`, `mqtt_loggers` now also contains the messages that your application publishes, so it can grow faster. If you read this table yourself, add `where('published', false)` to get only received messages. `/api/messages` returns both unless you pass `direction=received`.

#### A connection without `clientId` uses a clean session

Without a fixed `clientId`, `clean_session` set to `false` left an unused session on the broker after every restart. It is now ignored in that case. Set a `clientId` to receive the messages that were sent while you were offline.

#### Connection settings now apply without `auth`

`username`, `password`, `use_tls`, `timeout` and `alive_interval` used to be ignored unless the connection had `'auth' => true`. They now always apply, so check that the values in your `.env` are correct. Set `'auth' => false` on a connection to never send credentials.

#### Self-signed TLS certificates are rejected by default

Accepting them lets anyone on the network path intercept the connection.

- If you published the config before this release, it still contains `'self_signed_allowed' => true`. Change it to `false`.
- If your broker uses a private CA, make PHP trust it with `openssl.cafile` in `php.ini`. To accept any self-signed certificate, set `'self_signed_allowed' => true` on that connection.

#### Events and logs contain the connection name

`MqttMessageReceived::$broker` and `mqtt_loggers.broker` now contain the connection name (`default`) instead of a generated process name (`host-ab12`). `MqttListener` subclasses did not run before because of this, and listen to the `default` connection unless they set `$handleBroker`.

#### Only one supervisor per machine

`php artisan mqtt-broadcast` now refuses to start while another one is running on the same machine for the same application. To run several connections, list them under one environment.

#### Publish the dashboard assets again

The dashboard was rewritten and uses the new `/api/connections` endpoint. Run `php artisan vendor:publish --tag=mqtt-broadcast-assets --force`, then reload the page without the browser cache.

#### Old messages are deleted automatically

Logged messages are deleted after 24 hours and failed messages after 7 days. **This also removes the older rows that you have now.** To keep them, set `MQTT_TRIM_MESSAGES=0` and `MQTT_TRIM_FAILED=0`, or a number of hours, before you deploy. The supervisor queues the deletion every five minutes on the `logs.queue` queue, so a queue worker has to run.

#### Run the migrations

`php artisan migrate` adds indexes to `mqtt_loggers` and `mqtt_failed_jobs`, which can take a while on a large table, a column to `mqtt_loggers`, a column to `mqtt_brokers` and the tables `mqtt_topics`, `mqtt_message_counts`, `mqtt_paused_connections`, `mqtt_followed_topics` and `mqtt_hidden_topics`. Run it before you start the new version.

#### The dashboard counts messages without the log

The message numbers no longer come from `mqtt_loggers`, so they also work with `MQTT_LOG_ENABLE=false`. They start at zero after the upgrade. In `/api/connections` the message counts are never `null`, and `/api/topics` lists each topic per connection.

#### The health check is stricter and public

`/api/health` now answers 503 when any connection of the environment is down, not only when all of them are. It no longer needs access to the dashboard, but then returns only the status. Middleware of your own, such as `auth`, still applies to it.

#### Logs use the default database connection

`logs.connection` was `mysql` if you did not set it. It is now the default connection of your application. If your default is another one and your logs are in `mysql`, set `MQTT_LOG_CONNECTION=mysql`.

#### Let the queue finish before you deploy

`MqttMessageReceived` is stored in the queue in a new format, so that binary messages survive. Stop `mqtt-broadcast`, let the workers process the queued listeners, then deploy and restart both.

#### Publishing uses the QoS of the connection

`publish()` and `publishSync()` used QoS 0 unless you passed another value. They now use the `qos` of the connection. With QoS 1 or 2 the job also waits until the broker confirms the message, and fails after 10 seconds without a confirmation.

#### Rate limits count each message once

Messages were counted twice, so the real limit was half of the configured one. Lower `max_per_minute` and `max_per_second` if you had raised them to compensate. With the `throttle` strategy, messages over the limit are now postponed instead of being sent twice; `publishSync()` cannot postpone and throws `RateLimitExceededException`.

#### Retried failed jobs are removed when delivered

A failed job used to stay in the list after a retry, and "Retry all" sent it again. It is now deleted once the message is delivered. Before you use "Retry all", check for old failed jobs that were already delivered: those with a `retried_at` value are skipped.

#### Binary messages in the log

Messages that are not valid UTF-8 are stored in `mqtt_loggers` as `base64:` followed by the encoded content.

#### The console no longer prints message contents

`php artisan mqtt-broadcast` prints the topic and the size of each message.

## From 2.x to 3.0 (Future Release)

### Breaking Changes

#### 1. Model Renamed: `Brokers` → `BrokerProcess`

**What changed:**
- The Eloquent model `enzolarosa\MqttBroadcast\Models\Brokers` has been renamed to `BrokerProcess`
- This clarifies the distinction between the Model and the deprecated service class

**Database impact:**
- ✅ **No migration needed** - table name remains `mqtt_brokers`
- ✅ **No data loss** - existing data is preserved

**Action required:**
```php
// Before (v2.x)
use enzolarosa\MqttBroadcast\Models\Brokers;

$broker = Brokers::factory()->create();
$broker = Brokers::where('name', 'test')->first();

// After (v3.0)
use enzolarosa\MqttBroadcast\Models\BrokerProcess;

$broker = BrokerProcess::factory()->create();
$broker = BrokerProcess::where('name', 'test')->first();
```

**Factory changes:**
```php
// Before (v2.x)
use enzolarosa\MqttBroadcast\Database\Factories\BrokersFactory;

// After (v3.0)
use enzolarosa\MqttBroadcast\Database\Factories\BrokerProcessFactory;
```

**Repository changes:**
The `BrokerRepository` now returns `BrokerProcess` instances:
```php
// Before (v2.x)
public function create(string $name, string $connection): Brokers

// After (v3.0)
public function create(string $name, string $connection): BrokerProcess
```

**Find & Replace:**
Search for these patterns in your codebase and update:
- `use enzolarosa\MqttBroadcast\Models\Brokers` → `use enzolarosa\MqttBroadcast\Models\BrokerProcess`
- `Brokers::factory()` → `BrokerProcess::factory()`
- `Brokers::where(` → `BrokerProcess::where(`
- `Brokers::create(` → `BrokerProcess::create(`
- Type hints: `: Brokers` → `: BrokerProcess`
- Docblocks: `@return Brokers` → `@return BrokerProcess`

---

#### 2. Service Class Removed: `Brokers`

**What changed:**
- The `enzolarosa\MqttBroadcast\Brokers` service class has been removed
- Deprecated in v2.5.0, removed in v3.0

**Why:**
- This class was replaced by the new supervisor architecture in the H4 refactoring
- The new architecture provides better separation of concerns

**Migration path:**

| Old (Brokers) | New (v3.0) |
|---------------|------------|
| `Brokers::make()` | Use `BrokerRepository::create()` |
| `Brokers::find()` | Use `BrokerRepository::find()` |
| `Brokers::all()` | Use `BrokerRepository::all()` |
| `Brokers::client()` | Use `MqttClientFactory::create()` |
| `Brokers->monitor()` | Use `BrokerSupervisor::monitor()` |

**Example migration:**

```php
// Before (v2.x) - Using Brokers service
$brokers = new Brokers();
$brokers->make('default');
$brokers->monitor();

// After (v3.0) - Using new architecture
$repository = app(BrokerRepository::class);
$factory = app(MqttClientFactory::class);

$broker = $repository->create($repository->generateName(), 'default');
$client = $factory->create('default');

$supervisor = new BrokerSupervisor(
    connection: 'default',
    broker: $broker,
    client: $client,
    repository: $repository
);

$supervisor->monitor();
```

---

#### 3. Validator Class Deprecated: `BrokerValidator`

**What changed:**
- `enzolarosa\MqttBroadcast\Support\BrokerValidator` is now deprecated
- Use `MqttConnectionConfig::fromConnection()` instead for configuration validation
- Will be removed in v4.0

**Why:**
- `BrokerValidator` provides only basic validation (host, port, auth)
- `MqttConnectionConfig` provides comprehensive validation:
  - Port range validation (1-65535)
  - QoS validation (0-2)
  - Timeout validation (>0)
  - Type-safe configuration access
  - Better error messages with context
  - Immutable value object pattern

**Action required:**

```php
// Before (v2.x) - Using BrokerValidator
use enzolarosa\MqttBroadcast\Support\BrokerValidator;

BrokerValidator::validate('default'); // Throws if invalid

// After (v3.0) - Using MqttConnectionConfig
use enzolarosa\MqttBroadcast\Support\MqttConnectionConfig;

$config = MqttConnectionConfig::fromConnection('default'); // Throws if invalid
// Now you have a type-safe config object with validated values
$host = $config->host();
$port = $config->port();
$qos = $config->qos(); // Guaranteed to be 0, 1, or 2
```

**Benefits of migration:**
- ✅ More thorough validation (10+ validation rules)
- ✅ Type-safe configuration access with IDE autocomplete
- ✅ Descriptive error messages
- ✅ Immutable value object (thread-safe)
- ✅ Used internally by `MqttClientFactory` (consistency)

**Timeline:**
- v3.0: Deprecated, triggers deprecation notice
- v4.0: Removed

---

## From 1.x

You can go straight to 4.0. Read the sections above as well, and change these things in your application:

- **Listeners**: `processMessage()` in your `MqttListener` classes needs the return type `: void`. Without it PHP stops with a fatal error.
- **Default connection**: a listener without `$handleBroker` listened to `local`, and now listens to `default`. Add `protected string $handleBroker = 'local';`, or it stops without an error.
- **Command**: `mqtt-broadcast {broker}` is now one `mqtt-broadcast` for all connections. Replace the entries in Supervisor or systemd by a single one.
- **Environments**: list the connections of each environment, for example `'environments' => ['production' => ['local', 'remote']]`. The keys are the values of `APP_ENV` that you use. Without this only `default` runs.
- **Credentials**: rename `user` to `username`. Version 1 never sent the username and password, so make sure that they are correct.
- **Tables**: the package now creates `mqtt_loggers`, and keeps the table if your application already has it. Try the migrations on a copy of your database first.
- **Listeners start to work**: the last 1.x versions never called your `MqttListener` classes. Check what they do before you deploy, because they now run for every message.
- **Helper**: the package defines a global `mqttMessage()`, which replaces a function with the same name in your application. Rename yours.

---

## Need Help?

If you encounter issues during the upgrade process:
1. Check this document for the specific change
2. Review the [CHANGELOG.md](CHANGELOG.md) for detailed changes
3. Open an issue on GitHub with your specific case
