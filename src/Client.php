<?php

declare(strict_types=1);

namespace DataPlot;

/**
 * Sends events for many people at once. No method throws: analytics must never break or slow down
 * the app that uses it.
 */
final class Client
{
    private readonly Sender $sender;

    /** @var array<string, true> In lower case. */
    private array $blocked = [];

    /** @var array<string, mixed> */
    private array $context = [];

    /**
     * @param string $apiKey A project's write key. It can only send events.
     * @param string $host The address events are sent to. The setup page in DataPlot shows yours.
     * @param list<string> $blocked Properties with these names never leave your server, at any depth.
     * @param array<string, mixed> $context Sent with every event, such as `['app_version' => '1.2.0']`.
     * @param int $flushAt Send as soon as this many events are waiting, at most 500.
     * @param float $flushInterval For workers that run for long: send with the next event, once the
     *     oldest has waited this many seconds.
     * @param int $maxQueueSize Most events kept while they cannot be sent; the oldest go first.
     * @param float $timeout Give up on a request after this many seconds.
     * @param (callable(string): void)|null $logger Where to log. The error log of PHP unless you set it.
     */
    public function __construct(
        string $apiKey,
        string $host,
        array $blocked = [],
        array $context = [],
        int $flushAt = 20,
        float $flushInterval = 5.0,
        int $maxQueueSize = 1000,
        float $timeout = 3.0,
        bool $debug = false,
        ?callable $logger = null,
    ) {
        $this->sender = new Sender();
        $this->configure(
            apiKey: $apiKey,
            host: $host,
            blocked: $blocked,
            context: $context,
            flushAt: $flushAt,
            flushInterval: $flushInterval,
            maxQueueSize: $maxQueueSize,
            timeout: $timeout,
            debug: $debug,
            logger: $logger,
        );
        if (!$this->sender->isReady()) {
            $this->sender->warn('initialize needs an API key and a host: nothing will be sent');
        }
        // Not a destructor: PHP does not say when, or whether, those run after a fatal error.
        $sender = \WeakReference::create($this->sender);
        register_shutdown_function(static fn () => $sender->get()?->close());
    }

    /**
     * Who the next events are about: your own user ID, and what you know from their request. Without
     * any ID it is somebody new.
     *
     * @param string|null $anonymousId For people who are not signed in: any ID you can repeat, such as
     *     one from your session.
     * @param string|null $ip Their address, not your server's, to look up their country. DataPlot keeps
     *     the address itself only if the project's data policy says so.
     * @param string|null $userAgent Of their request, to know their browser and system.
     */
    public function person(
        ?string $userId = null,
        ?string $anonymousId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): Person {
        return new Person($this->emit(...), $userId, $anonymousId, $ip, $userAgent);
    }

    /** Sends every waiting event now. */
    public function flush(): void
    {
        $this->sender->flush();
    }

    /** Sends what is left and stops. Also done when PHP is done with the request or the script. */
    public function shutdown(): void
    {
        $this->sender->close();
    }

    /**
     * Changes options later, by the names they have in the constructor. What is missing or makes no
     * sense stays as it was.
     */
    public function configure(mixed ...$options): void
    {
        try {
            $this->sender->configure($options);
            if (is_array($options['blocked'] ?? null)) {
                $this->blocked = [];
                foreach (array_filter($options['blocked'], is_string(...)) as $name) {
                    $this->blocked[Event::lower($name)] = true;
                }
            }
            if (is_array($options['context'] ?? null)) {
                $this->context = Event::copy($options['context'], []);
            }
        } catch (\Throwable $error) {
            $this->sender->warn("ignored options that make no sense: {$error->getMessage()}");
        }
    }

    /** Logs what the SDK does. */
    public function debug(bool $on = true): void
    {
        $this->sender->configure(['debug' => $on]);
    }

    /**
     * @param array<string, string|null> $who
     * @param array<mixed>|null $properties
     * @param array<string, string|null> $details
     */
    private function emit(string $name, array $who, ?array $properties, array $details): void
    {
        try {
            if (!Event::isId($name) || trim($name) === '') {
                throw new CannotSend('an event needs a name of at most 200 characters');
            }
            $present = static fn (mixed $value): bool => $value !== null;
            // The ingestion service turns the address and the user agent into a country and a browser,
            // and then only keeps what the project's data policy allows.
            $context = array_filter([
                'ip' => $who['ip'] ?? null,
                'user_agent' => $who['user_agent'] ?? null,
                ...$this->context,
                ...$details,
                'library' => 'dataplot-php',
                'library_version' => Version::NUMBER,
                'platform' => 'server',
            ], $present);
            $copy = $properties === null ? null : (object) Event::copy($properties, $this->blocked);
            $this->sender->add($name, Event::encode(array_filter([
                'event_id' => Event::uuid(),
                'event' => $name,
                'user_id' => $who['user_id'] ?? null,
                'anonymous_id' => $who['anonymous_id'] ?? null,
                'timestamp' => Event::now(),
                'properties' => $copy,
                'context' => $context,
            ], $present)));
        } catch (\Throwable $error) {
            $this->sender->log("dropped \"{$name}\": {$error->getMessage()}");
        }
    }
}
