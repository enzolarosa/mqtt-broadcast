# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Three situations matter equally:

- A Laravel developer who was alerted that messages stopped, and has to find where and fix it.
- A Laravel developer building a feature locally, who watches messages arrive and inspects payloads.
- An operations team that keeps the page open all day and may not know the code.

## Product Purpose

MQTT Broadcast connects a Laravel application to one or more MQTT brokers. A supervisor process receives messages and dispatches Laravel events; publishing goes through the Laravel queue. The dashboard succeeds when it answers "are messages flowing, and if not, where did they stop?" without misleading the reader.

## Positioning

The Laravel Horizon pattern applied to MQTT: a supervised, long-running process with its own dashboard, installed as a package inside the application.

## Operating Context

- Started with `php artisan mqtt-broadcast`, normally under a process monitor. One process per machine holds all its connections.
- The dashboard lives inside the host application at a configurable path. It is open in the `local` environment and behind the `viewMqttBroadcast` gate elsewhere.
- It refreshes by polling.

## Capabilities and Constraints

- The number of connections is unknown: one must look complete, and many must stay readable.
- A connection is a configured broker (host, port, credentials). A supervisor is the process that serves it. The interface uses these two terms.
- The message log holds received messages only, and only when `MQTT_LOG_ENABLE` is on. It is off by default.
- Failed jobs are messages that could not be published. Retrying one publishes it again; the record disappears once it is delivered.
- Connection state is derived from the age of the supervisor heartbeat. The page must not claim more than that.
- The built assets are committed and served by the host application, so the page cannot depend on external services such as font CDNs.

## Evidence on Hand

No customers, testimonials or benchmarks. No logo.

## Product Principles

1. Never show a healthy state that the data does not prove.
2. Name the connection and the cause, not only the symptom.
3. A failed message can be a command to a physical device. Retrying one message takes one click; bulk retries and every deletion first show how many messages and which connection.
4. Keep the last known data visible when a refresh fails, and say how old it is.

## Accessibility & Inclusion

Text contrast of at least 4.5:1 in light and dark themes. State is never shown by colour alone. Every action works on a phone and with a keyboard.
