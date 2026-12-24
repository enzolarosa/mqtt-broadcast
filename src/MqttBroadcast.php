<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast;

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Exceptions\MqttBroadcastException;
use enzolarosa\MqttBroadcast\Jobs\MqttMessageJob;
use enzolarosa\MqttBroadcast\Support\RateLimitService;

class MqttBroadcast
{
    public static function received(string $topic, string $message, string $broker = 'default'): void
    {
        event(new MqttMessageReceived($topic, $message, $broker));
    }

    public static function publish(
        string $topic,
        string $message,
        string $broker = 'default',
        ?int $qos = null,
    ): void {
        self::validateBrokerConfiguration($broker);

        self::rejectWhenRateLimited($broker);

        MqttMessageJob::dispatch($topic, $message, $broker, $qos);
    }

    public static function publishSync(
        string $topic,
        mixed $message,
        string $broker = 'default',
        ?int $qos = null,
    ): void {
        self::validateBrokerConfiguration($broker);

        self::rejectWhenRateLimited($broker);

        MqttMessageJob::dispatchSync($topic, $message, $broker, $qos);
    }

    public static function getTopic(string $topic, string $broker = 'default'): string
    {
        self::validateBrokerConfiguration($broker);

        $prefix = config("mqtt-broadcast.connections.{$broker}.prefix", '');

        return $prefix.$topic;
    }

    /**
     * Get the CSS for the MQTT Broadcast dashboard.
     */
    public static function css(): string
    {
        $manifest = static::manifest();

        $cssFiles = collect($manifest)
            ->filter(fn ($asset) => isset($asset['isEntry']) && $asset['isEntry'])
            ->flatMap(fn ($asset) => array_merge(
                [$asset['file'] ?? null],
                $asset['css'] ?? []
            ))
            ->filter()
            ->unique()
            ->filter(fn ($file) => str_ends_with($file, '.css'))
            ->map(fn ($file) => '<link rel="stylesheet" href="'.asset("vendor/mqtt-broadcast/{$file}").'">')
            ->implode("\n        ");

        return $cssFiles;
    }

    /**
     * Get the JavaScript for the MQTT Broadcast dashboard.
     */
    public static function js(): string
    {
        $manifest = static::manifest();

        $jsFiles = collect($manifest)
            ->filter(fn ($asset) => isset($asset['isEntry']) && $asset['isEntry'])
            ->map(fn ($asset) => $asset['file'] ?? null)
            ->filter()
            ->filter(fn ($file) => str_ends_with($file, '.js'))
            ->map(fn ($file) => '<script type="module" src="'.asset("vendor/mqtt-broadcast/{$file}").'"></script>')
            ->implode("\n    ");

        return $jsFiles;
    }

    /**
     * Enforce the 'reject' strategy. The job itself enforces 'throttle'.
     */
    protected static function rejectWhenRateLimited(string $broker): void
    {
        if (config('mqtt-broadcast.rate_limiting.strategy', 'reject') === 'reject') {
            app(RateLimitService::class)->attempt($broker);
        }
    }

    protected static function validateBrokerConfiguration(string $broker): void
    {
        $brokerConfig = config("mqtt-broadcast.connections.{$broker}");

        throw_if(
            is_null($brokerConfig),
            MqttBroadcastException::brokerNotConfigured($broker)
        );

        throw_if(
            ! isset($brokerConfig['host']),
            MqttBroadcastException::brokerMissingConfiguration($broker, 'host')
        );

        throw_if(
            ! isset($brokerConfig['port']),
            MqttBroadcastException::brokerMissingConfiguration($broker, 'port')
        );
    }

    /**
     * Load the Vite manifest file.
     */
    protected static function manifest(): array
    {
        // Try published location first (in Laravel app)
        $manifestPath = public_path('vendor/mqtt-broadcast/manifest.json');

        // Fallback to package location (for development)
        if (! file_exists($manifestPath)) {
            $packageManifest = __DIR__.'/../public/vendor/mqtt-broadcast/manifest.json';
            if (file_exists($packageManifest)) {
                $manifestPath = $packageManifest;
            } else {
                return [];
            }
        }

        return json_decode(file_get_contents($manifestPath), true) ?? [];
    }
}
