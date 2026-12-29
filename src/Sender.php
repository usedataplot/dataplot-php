<?php

declare(strict_types=1);

namespace DataPlot;

/**
 * Holds events and gets them to the ingestion service. PHP has nothing that runs in the background,
 * so this sends when enough events are waiting, and when the request or the script is done.
 *
 * @internal
 */
final class Sender
{
    /** How often one flush tries, with a short and partly random wait in between. */
    private const ATTEMPTS = 3;
    private const FIRST_DELAY = 0.1;
    /** After a failed flush, events wait this many seconds before they are sent by themselves. */
    private const REST = 30.0;
    /** How long to wait after a `402`, unless the server says. */
    private const PAUSE = 300.0;
    /** The longest `Retry-After` we honour, so a bad header cannot stop sending for good. */
    private const LONGEST_RETRY_AFTER = 600.0;

    private string $apiKey = '';
    private string $host = '';
    private int $flushAt = 20;
    private float $flushInterval = 5.0;
    private int $maxQueueSize = 1000;
    private float $timeout = 3.0;
    private bool $isDebug = false;
    private ?\Closure $logger = null;

    /** @var array<int, array{name: string, body: string}> By number, in order. */
    private array $queue = [];
    private int $last = 0;
    /** When the oldest event began to wait. */
    private float $since = 0.0;
    private float $restUntil = 0.0;
    private float $pausedUntil = 0.0;
    private bool $isRefused = false;
    private bool $isClosed = false;
    private bool $isSending = false;

    /** @param array<mixed> $options */
    public function configure(array $options): void
    {
        $apiKey = $options['apiKey'] ?? null;
        if (is_string($apiKey) && trim($apiKey) !== '' && trim($apiKey) !== $this->apiKey) {
            $this->apiKey = trim($apiKey);
            $this->isRefused = false;
        }
        if (is_string($options['host'] ?? null) && $options['host'] !== '') {
            $this->host = rtrim($options['host'], '/');
        }
        $number = static fn (string $name, float $least, float $most, float $fallback): float =>
            is_int($options[$name] ?? null) || is_float($options[$name] ?? null)
                ? min(max((float) $options[$name], $least), $most)
                : $fallback;
        $this->flushAt = (int) $number('flushAt', 1, Event::BATCH, $this->flushAt);
        $this->flushInterval = $number('flushInterval', 0, 86_400, $this->flushInterval);
        $this->maxQueueSize = (int) $number('maxQueueSize', 1, 100_000, $this->maxQueueSize);
        $this->timeout = $number('timeout', 0.001, 86_400, $this->timeout);
        if (is_bool($options['debug'] ?? null)) {
            $this->isDebug = $options['debug'];
        }
        if (is_callable($options['logger'] ?? null)) {
            $this->logger = \Closure::fromCallable($options['logger']);
        }
    }

    public function isReady(): bool
    {
        return $this->apiKey !== '' && $this->host !== '';
    }

    public function log(string $message): void
    {
        if ($this->isDebug) {
            $this->warn($message);
        }
    }

    public function warn(string $message): void
    {
        try {
            $this->logger ? ($this->logger)("[dataplot] {$message}") : error_log("[dataplot] {$message}");
        } catch (\Throwable) {
            // A logger that does not work is no reason to stop.
        }
    }

    public function add(string $name, string $body): void
    {
        if ($this->isClosed) {
            $this->log("dropped {$name}: the client was shut down");
            return;
        }
        $now = self::clock();
        if ($this->queue === []) {
            $this->since = $now;
        }
        $this->queue[++$this->last] = ['name' => $name, 'body' => $body];
        $this->log("queued {$name}");
        while (count($this->queue) > $this->maxQueueSize) {
            unset($this->queue[array_key_first($this->queue)]);
            $this->log('dropped the oldest unsent event: the queue is full');
        }
        $isDue = count($this->queue) >= $this->flushAt || $now - $this->since >= $this->flushInterval;
        if ($isDue && $now >= $this->restUntil) {
            $this->flush();
        }
    }

    /** Sends every waiting event now. Never throws. */
    public function flush(): void
    {
        if ($this->isSending) {
            return;
        }
        $this->isSending = true;
        try {
            for ($attempt = 1; !$this->sendQueue(); $attempt++) {
                if ($attempt >= self::ATTEMPTS || $this->restUntil > self::clock()) {
                    $this->restUntil = max($this->restUntil, self::clock() + self::REST);
                    $this->log('could not send: the events wait');
                    break;
                }
                // Half of it is random, so many servers do not retry at the same moment.
                $longest = self::FIRST_DELAY * 2 ** $attempt;
                usleep((int) (1e6 * $longest * (1 + mt_rand() / mt_getrandmax()) / 2));
            }
        } catch (\Throwable $error) {
            $this->log("could not send: {$error->getMessage()}");
        } finally {
            $this->isSending = false;
        }
    }

    public function close(): void
    {
        $this->isClosed = true;
        $this->flush();
    }

    private static function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    private function canSend(): bool
    {
        return $this->isReady() && !$this->isRefused && self::clock() >= $this->pausedUntil;
    }

    /** False if something has to be tried again. */
    private function sendQueue(): bool
    {
        $this->restUntil = 0.0;
        while ($this->queue !== [] && $this->canSend()) {
            if (!$this->deliver($this->nextBatch())) {
                return false;
            }
        }
        return true;
    }

    /**
     * The oldest events that fit in one request.
     *
     * @return non-empty-array<int, array{name: string, body: string}>
     */
    private function nextBatch(): array
    {
        $batch = [];
        $size = Event::OVERHEAD;
        foreach ($this->queue as $number => $event) {
            $size += strlen($event['body']) + Event::OVERHEAD;
            if ($batch !== [] && ($size > Event::BODY_BYTES || count($batch) >= Event::BATCH)) {
                break;
            }
            $batch[$number] = $event;
        }
        assert($batch !== []);
        return $batch;
    }

    /**
     * Sends one batch, and removes from the queue whatever must not be sent again. False if it has to
     * be tried again.
     *
     * @param non-empty-array<int, array{name: string, body: string}> $batch
     */
    private function deliver(array $batch): bool
    {
        $count = count($batch);
        [$status, $answer, $retryAfter] = $this->post($batch);
        if ($status === 0) {
            $this->log("could not reach {$this->host}: {$answer}");
            return false;
        }
        if ($status === 401) {
            $this->isRefused = true;
            $this->warn('the API key was refused (401): stopped sending');
            return true;
        }
        if ($status === 413 && $count > 1) {
            $this->log("batch too large (413): splitting {$count} events in two");
            foreach (array_chunk($batch, max(1, intdiv($count + 1, 2)), true) as $half) {
                if ($this->canSend() && !$this->deliver($half)) {
                    return false;
                }
            }
            return true;
        }
        if ($status === 408 || $status === 429 || $status >= 500) {
            $this->log("the server answered {$status}");
            if ($status === 429 && $retryAfter !== null) {
                $this->restUntil = self::clock() + $retryAfter;
            }
            return false;
        }
        // Sent, or a request that cannot be helped by sending it again.
        $this->queue = array_diff_key($this->queue, $batch);
        if ($status === 402) {
            $this->pausedUntil = self::clock() + ($retryAfter ?? self::PAUSE);
            $this->log("dropped {$count} events: the allowance is used up (402), pausing");
        } elseif ($status >= 300) {
            $this->log("dropped {$count} events: the server answered {$status} {$answer}");
        } else {
            $this->logSent(array_values($batch), $answer);
        }
        return true;
    }

    /**
     * @param array<int, array{name: string, body: string}> $batch
     *
     * @return array{int, string, float|null} The status, or 0 without an answer; the answer or what
     *     went wrong; and `Retry-After` in seconds.
     */
    private function post(array $batch): array
    {
        // So the server can correct the clock of this machine.
        $sentAt = ',"sent_at":"' . Event::now() . '"}';
        $events = array_map(static fn (array $event): string => substr($event['body'], 0, -1) . $sentAt, $batch);
        $retryAfter = null;
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => "{$this->host}/v1/events",
            CURLOPT_POSTFIELDS => '{"events":[' . implode(',', $events) . ']}',
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$this->apiKey}",
                'Content-Type: application/json',
                // Without this, curl asks first whether it may send more than a megabyte.
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) ($this->timeout * 1000)),
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = self::seconds(trim(substr($line, 12)));
                }
                return strlen($line);
            },
        ]);
        $answer = curl_exec($curl);
        return is_string($answer)
            ? [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer, $retryAfter]
            : [0, curl_error($curl), null];
    }

    /** What a `Retry-After` header asks for. It holds seconds or a date. */
    private static function seconds(string $header): ?float
    {
        $date = is_numeric($header) ? null : strtotime($header);
        if ($date === false) {
            return null;
        }
        $seconds = $date === null ? (float) $header : (float) ($date - time());
        return min(max($seconds, 0.0), self::LONGEST_RETRY_AFTER);
    }

    /**
     * The server may accept a batch and still reject some of its events.
     *
     * @param list<array{name: string, body: string}> $batch
     */
    private function logSent(array $batch, string $answer): void
    {
        if (!$this->isDebug) {
            return;
        }
        $this->log('sent ' . count($batch) . ' events');
        $result = json_decode($answer, true);
        $rejected = is_array($result) && is_array($result['rejected'] ?? null) ? $result['rejected'] : [];
        foreach ($rejected as $rejection) {
            $this->log('rejected ' . json_encode($rejection));
        }
    }
}
