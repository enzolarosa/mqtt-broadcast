# Rate Limiting

## Overview

The `RateLimitService` protects MQTT brokers from being overwhelmed by excessive publish traffic. It provides a two-layer rate limiting system (per-second and per-minute) with two enforcement strategies (reject and throttle), per-connection isolation or global shared limits, and per-connection limit overrides.

Each message is counted once. Where the limit is enforced depends on the strategy:
1. **`reject`** — `MqttBroadcast::publish()` and `publishSync()` throw `RateLimitExceededException` to the caller, before `MqttMessageJob` is dispatched
2. **`throttle`** — `MqttMessageJob` checks the limit right before it publishes, and postpones the message when the limit is reached

## Architecture

The service wraps Laravel's `Illuminate\Cache\RateLimiter` with MQTT-specific semantics. It uses cache-backed counters with automatic TTL expiry — 1-second windows for per-second limits, 60-second windows for per-minute limits. No database tables are required.

Key design decisions:
- **Two time windows** — per-second for burst protection, per-minute for sustained throughput control. Both are checked independently; the most restrictive limit wins.
- **Cache-based counters** — uses Laravel's `RateLimiter` (which wraps the configured cache driver) for atomic increment/decrement. No custom storage.
- **Per-connection isolation by default** — each broker connection gets its own counter namespace. Can be switched to global mode for shared rate pools.
- **Per-connection overrides** — individual connections can define their own limits, overriding the global defaults.
- **Strategy pattern** — `reject` throws immediately (fail-fast), `throttle` queues the message again with a delay (back-pressure).

## How It Works

### Rate Check Flow

With `reject`, `publish()` and `publishSync()` call `attempt($connection)`: it counts the message, or throws when the limit is reached. A job that is already queued is not checked again.

With `throttle`, `MqttMessageJob::throttled()` runs before the message is published:

1. Call `allows($connection)` — checks both per-second and per-minute counters
2. If allowed: call `hit($connection)` to increment counters, then publish
3. If blocked: dispatch a copy of the job, delayed by `availableIn($connection)` seconds, and stop

### Counter Mechanics

Each connection maintains up to two cache keys:

- `mqtt_rate_limit:{connection}:second` — TTL: 1 second, max: `max_per_second`
- `mqtt_rate_limit:{connection}:minute` — TTL: 60 seconds, max: `max_per_minute`

When `by_connection` is `false`, the key becomes `mqtt_rate_limit:global:{window}` — all connections share the same counters.

The `allows()` method checks `tooManyAttempts()` for each configured window (null limits are skipped). The `hit()` method increments both counters with their respective TTLs (1s and 60s). The `remaining()` method returns `min(remaining_second, remaining_minute)` — the most restrictive value.

### Limit Resolution

Limits are resolved with a two-tier fallback:

1. **Per-connection override**: `mqtt-broadcast.connections.{name}.rate_limiting.max_per_minute` / `max_per_second`
2. **Global default**: `mqtt-broadcast.defaults.connection.rate_limiting.max_per_minute` / `max_per_second`

If both per-second and per-minute are `null`, the connection effectively has no limit (even if rate limiting is enabled globally).

### Error Handling: Reject vs Throttle

When `handleRateLimitExceeded()` fires, it first determines which limit was hit (per-second takes priority if both are exceeded), then branches on strategy:

**Reject strategy** (`strategy: 'reject'`):
- Throws `RateLimitExceededException` with connection name, limit value, window name, and retry-after seconds
- The caller of `publish()` receives the exception; nothing is queued and nothing is added to the failed jobs

**Throttle strategy** (`strategy: 'throttle'`):
- The job dispatches a delayed copy of itself and stops, so the message is published once, after the rate window resets
- It is a new job because `release()` would use up an attempt: with `--tries=1` the message would end up in the failed jobs
- Without a queue (`publishSync()` or the `sync` driver) the message cannot be postponed, so `RateLimitExceededException` is thrown
- Postponed messages can be delivered in a different order

### Config Resolution Per Call

Every public method reads `config()` on every invocation — no values are cached after construction:

- `allows()` → `isEnabled()` reads `config('mqtt-broadcast.rate_limiting.enabled')`, `getKey()` reads `config('mqtt-broadcast.rate_limiting.by_connection')`, `getLimitsForConnection()` reads 2 config keys
- `hit()` → same 4 config reads
- `remaining()` → same 4 config reads
- `availableIn()` → same 4 config reads
- `handleRateLimitExceeded()` → `config('mqtt-broadcast.rate_limiting.strategy')` + `availableIn()` + `getLimitsForConnection()` + `getKey()`

This is by design — it allows runtime config changes to take effect immediately without restarting workers. But it adds overhead proportional to message throughput.

### Singleton Cache Driver Lock

The constructor resolves the cache driver once at instantiation time and freezes it into `$this->limiter`:

```php
$driver = config('mqtt-broadcast.rate_limiting.cache_driver');
$cache = $driver ? Cache::driver($driver) : Cache::store();
$this->limiter = new RateLimiter($cache);
```

Because `RateLimitService` is registered as a singleton in `ServiceBindings`, the cache driver is locked for the entire process lifetime. Changing `MQTT_RATE_LIMIT_CACHE_DRIVER` at runtime has no effect until the process restarts. Note the naming inconsistency: `Cache::driver()` for explicit config vs `Cache::store()` for default — these are functionally identical but use different method names.

### clear() Bypasses isEnabled()

`clear()` is the only public method that does **not** check `isEnabled()` before executing. It always clears both cache keys regardless of whether rate limiting is enabled. This means `clear()` works even when rate limiting is globally disabled — arguably correct for cleanup purposes, but inconsistent with the guard pattern used by `allows()`, `hit()`, `remaining()`, and `availableIn()`.

## Key Components

| File | Class/Method | Responsibility |
|------|-------------|----------------|
| `src/Support/RateLimitService.php` | `RateLimitService` | Core service: check, enforce, and track rate limits |
| `src/Support/RateLimitService.php` | `allows()` | Non-destructive check: can this connection publish? |
| `src/Support/RateLimitService.php` | `attempt()` | Check + hit + throw if blocked (reject strategy) |
| `src/Support/RateLimitService.php` | `hit()` | Increment both window counters after successful check |
| `src/Support/RateLimitService.php` | `remaining()` | Get remaining attempts (most restrictive window) |
| `src/Support/RateLimitService.php` | `availableIn()` | Get seconds until rate limit resets |
| `src/Support/RateLimitService.php` | `clear()` | Reset both window counters for a connection |
| `src/Support/RateLimitService.php` | `handleRateLimitExceeded()` | Branch on strategy: throw or return delay |
| `src/Support/RateLimitService.php` | `getLimitsForConnection()` | Resolve per-connection overrides → global fallback |
| `src/Support/RateLimitService.php` | `getKey()` | Build cache key: per-connection or global |
| `src/Support/RateLimitService.php` | `isEnabled()` | Check `rate_limiting.enabled` config |
| `src/Exceptions/RateLimitExceededException.php` | `RateLimitExceededException` | Structured exception with connection, limit, window, retryAfter (extends `RuntimeException`) |
| `src/Exceptions/RateLimitExceededException.php` | `getConnection()` / `getLimit()` / `getWindow()` / `getRetryAfter()` | Accessor methods for structured exception context |
| `src/Jobs/MqttMessageJob.php` | `throttled()` | Enforces the `throttle` strategy: postpones the message |
| `src/MqttBroadcast.php` | `publish()` | Enforces the `reject` strategy: `attempt()` before `dispatch()` |
| `src/MqttBroadcast.php` | `publishSync()` | Enforces the `reject` strategy: `attempt()` before `dispatchSync()` |

## Configuration

### Global Rate Limiting Settings

```php
// config/mqtt-broadcast.php (not published by default — set via config())
'rate_limiting' => [
    'enabled'       => env('MQTT_RATE_LIMIT_ENABLED', true),
    'strategy'      => env('MQTT_RATE_LIMIT_STRATEGY', 'reject'),   // 'reject' | 'throttle'
    'by_connection'  => env('MQTT_RATE_LIMIT_BY_CONNECTION', true),  // true = per-connection, false = global
    'cache_driver'   => env('MQTT_RATE_LIMIT_CACHE_DRIVER'),         // null = default cache driver
],
```

### Default Connection Limits

```php
'defaults' => [
    'connection' => [
        'rate_limiting' => [
            'max_per_minute' => 1000,  // null to disable minute window
            'max_per_second' => null,  // null to disable second window
        ],
    ],
],
```

### Per-Connection Overrides

```php
'connections' => [
    'high-priority' => [
        'host' => '...',
        'rate_limiting' => [
            'max_per_minute' => 5000,  // Higher limit for priority traffic
        ],
    ],
    'low-priority' => [
        'host' => '...',
        'rate_limiting' => [
            'max_per_minute' => 100,   // Restricted connection
            'max_per_second' => 5,
        ],
    ],
],
```

| Config Key | Type | Default | Description |
|-----------|------|---------|-------------|
| `rate_limiting.enabled` | `bool` | `true` | Master switch for rate limiting |
| `rate_limiting.strategy` | `string` | `'reject'` | `reject` = throw exception, `throttle` = requeue with delay |
| `rate_limiting.by_connection` | `bool` | `true` | `true` = isolated counters per connection, `false` = shared global counter |
| `rate_limiting.cache_driver` | `?string` | `null` | Cache driver for counters (null = app default) |
| `defaults.connection.rate_limiting.max_per_minute` | `?int` | `1000` | Messages per 60s window (null = no minute limit) |
| `defaults.connection.rate_limiting.max_per_second` | `?int` | `null` | Messages per 1s window (null = no second limit) |

## Error Handling

| Scenario | Behavior |
|----------|----------|
| Rate limiting disabled (`enabled: false`) | `allows()` always returns `true`, `remaining()` returns `PHP_INT_MAX`, `hit()` is a no-op. `clear()` still executes (no `isEnabled()` guard) |
| Both `max_per_minute` and `max_per_second` are `null` | Effectively unlimited — no counters are checked or incremented. `hit()` is a no-op but `allows()` still reads config twice |
| Strategy `reject` + limit exceeded | `publish()` and `publishSync()` throw `RateLimitExceededException` |
| Strategy `throttle` + limit exceeded | A delayed copy of the job is queued. Without a queue, `RateLimitExceededException` is thrown |
| Per-second and per-minute both exceeded | `handleRateLimitExceeded` reports per-second as the violated window (checked first) |
| Cache driver unavailable | Laravel's `RateLimiter` will throw — job fails with infrastructure error |
| `availableIn()` when not exceeded | Returns `0` — only calculates delay for actually-exceeded windows. If called before limit is hit, always returns 0 |
| Unknown strategy string | The limit is not enforced. No validation of strategy value |
| Concurrent workers | The check and the count are separate steps, so workers that check at the same moment can exceed the limit slightly |

## Mermaid Diagrams

### Rate Check Flow

```mermaid
flowchart TD
    A[publish / publishSync] --> B{strategy?}
    B -->|reject| C{limit reached?}
    C -->|Yes| D[RateLimitExceededException to the caller]
    C -->|No| E[count, then dispatch job]
    E --> F[PUBLISH]
    B -->|throttle| G[dispatch job]
    G --> H{limit reached?}
    H -->|No| I[count]
    I --> F
    H -->|Yes, queued| J[dispatch delayed copy, stop]
    J --> H
    H -->|Yes, no queue| D
```

### Limit Resolution

```mermaid
flowchart TD
    A[getLimitsForConnection] --> B{Per-connection override exists?}
    B -->|Yes| C[Use connection.rate_limiting.max_per_minute]
    B -->|No| D[Use defaults.connection.rate_limiting.max_per_minute]
    A --> E{Per-connection override exists?}
    E -->|Yes| F[Use connection.rate_limiting.max_per_second]
    E -->|No| G[Use defaults.connection.rate_limiting.max_per_second]
    C --> H[Return limits array]
    D --> H
    F --> H
    G --> H
```

### Two-Window Counter State Machine

```mermaid
stateDiagram-v2
    [*] --> Allowed: counter < max
    Allowed --> Allowed: hit() → increment counter
    Allowed --> Exceeded: counter >= max
    Exceeded --> Exceeded: allows() → false
    Exceeded --> Allowed: TTL expires (1s or 60s)
    Exceeded --> Allowed: clear() called
```

### Cache Key Strategy

```mermaid
flowchart LR
    A[getKey] --> B{by_connection?}
    B -->|true| C["mqtt_rate_limit:{connection}"]
    B -->|false| D[mqtt_rate_limit:global]
    C --> E[":second"]
    C --> F[":minute"]
    D --> E
    D --> F
```

### attempt() Internal Flow

```mermaid
flowchart TD
    A["attempt(connection)"] --> B{isEnabled?}
    B -->|No| C[return — no-op]
    B -->|Yes| D["allows(connection)"]
    D -->|true| E["hit(connection)"]
    E --> F[return — success]
    D -->|false| G["handleRateLimitExceeded(connection)"]
    G --> H{strategy?}
    H -->|reject| I["throw RateLimitExceededException"]
    H -->|throttle or unknown| J["return retryAfter int"]
```
