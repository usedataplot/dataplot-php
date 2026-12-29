<?php

declare(strict_types=1);

namespace DataPlot;

/**
 * Records what happens in your backend, for the person it happened to.
 *
 *     DataPlot::initialize('dp_…', 'https://…');
 *     DataPlot::person('user_123')->track('invoice_paid', ['amount' => 49]);
 */
final class DataPlot
{
    private static ?Client $shared = null;

    private static ?Client $nowhere = null;

    /**
     * Starts the shared client that `person` and the rest use. Do it once, where your app starts.
     *
     * @param mixed ...$options Those of `Client`, by name, such as `flushAt: 50`.
     */
    public static function initialize(string $apiKey, string $host, mixed ...$options): Client
    {
        if (self::$shared === null) {
            self::$shared = new Client($apiKey, $host);
            self::$shared->configure(...$options);
        } else {
            self::$shared->configure(...['apiKey' => $apiKey, 'host' => $host, ...$options]);
        }
        return self::$shared;
    }

    /** Who the next events are about: your own user ID, and what you know from their request. */
    public static function person(
        ?string $userId = null,
        ?string $anonymousId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): Person {
        return self::client('person')->person($userId, $anonymousId, $ip, $userAgent);
    }

    /** Sends every waiting event now. */
    public static function flush(): void
    {
        self::client('flush')->flush();
    }

    /** Sends what is left and stops. Also done when PHP is done with the request or the script. */
    public static function shutdown(): void
    {
        self::client('shutdown')->shutdown();
    }

    /** Changes options after `initialize`, by name, such as `flushAt: 50`. */
    public static function configure(mixed ...$options): void
    {
        self::client('configure')->configure(...$options);
    }

    /** Logs what the SDK does. */
    public static function debug(bool $on = true): void
    {
        self::client('debug')->debug($on);
    }

    private static function client(string $method): Client
    {
        if (self::$shared !== null) {
            return self::$shared;
        }
        error_log("[dataplot] call DataPlot::initialize before {$method}");
        // There is nowhere to send to, so this one drops everything.
        if (self::$nowhere === null) {
            self::$nowhere = new Client('none', 'none');
            self::$nowhere->shutdown();
        }
        return self::$nowhere;
    }
}
