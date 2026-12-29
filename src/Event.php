<?php

declare(strict_types=1);

namespace DataPlot;

/**
 * What an event may hold, and how it is written.
 *
 * @internal
 */
final class Event
{
    // The same numbers as the ingestion service.
    public const MAX_BYTES = 32 * 1024;
    public const BODY_BYTES = 1024 * 1024;
    public const BATCH = 500;
    public const NAME_LENGTH = 200;
    public const DEPTH = 5;
    public const DESCRIPTION_LENGTH = 500;
    /** Room for `sent_at` and the comma between events, when estimating a request's size. */
    public const OVERHEAD = 64;

    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION;

    public static function now(): string
    {
        return self::time(new \DateTimeImmutable());
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Characters in UTF-8, without needing the extension for it. */
    private static function length(string $text): int
    {
        return (int) preg_match_all('/[^\x80-\xBF]/', $text);
    }

    public static function isId(?string $id): bool
    {
        return $id !== null && $id !== '' && self::length($id) <= self::NAME_LENGTH;
    }

    public static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /** `Checkout completed!` becomes `checkout_completed`. Letters of any language stay. */
    public static function toId(string $name): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', self::lower($name)), '_');
    }

    public static function text(?string $text, int $length): ?string
    {
        if ($text === null || preg_match("/^.{1,{$length}}/su", trim($text), $found) !== 1) {
            return null;
        }
        return $found[0];
    }

    /**
     * Copied now, so later changes by the caller are not sent. Without the blocked names.
     *
     * @param array<mixed> $properties
     * @param array<string, true> $blocked
     *
     * @return array<string, mixed>
     */
    public static function copy(array $properties, array $blocked, int $depth = 1): array
    {
        // Also what stops an array that contains itself.
        if ($depth > self::DEPTH) {
            throw new CannotSend('its properties are nested more than ' . self::DEPTH . ' deep');
        }
        $copy = [];
        foreach ($properties as $name => $value) {
            $name = (string) $name;
            if (!isset($blocked[self::lower($name)]) && self::canSend($value)) {
                $copy[$name] = self::copyValue($value, $blocked, $depth + 1);
            }
        }
        return $copy;
    }

    /** @param array<string, true> $blocked */
    private static function copyValue(mixed $value, array $blocked, int $depth): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return self::time($value);
        }
        if ($value instanceof \JsonSerializable) {
            // It may answer with something that is one too.
            return $depth > self::DEPTH + 1
                ? throw new CannotSend('its properties are nested too deep')
                : self::copyValue($value->jsonSerialize(), $blocked, $depth + 1);
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if ($value instanceof \stdClass) {
            return (object) self::copy((array) $value, $blocked, $depth);
        }
        if (is_float($value) && !is_finite($value)) {
            return null;
        }
        if (!is_array($value)) {
            return self::canSend($value) ? $value : null;
        }
        $copy = self::copy($value, $blocked, $depth);
        return array_is_list($value) ? array_values($copy) : (object) $copy;
    }

    private static function canSend(mixed $value): bool
    {
        return $value === null || is_scalar($value) || is_array($value)
            || $value instanceof \DateTimeInterface || $value instanceof \JsonSerializable
            || $value instanceof \UnitEnum || $value instanceof \Stringable
            || $value instanceof \stdClass;
    }

    private static function time(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @param array<string, mixed> $event */
    public static function encode(array $event): string
    {
        $body = json_encode($event, self::JSON);
        if (strlen($body) + self::OVERHEAD > self::MAX_BYTES) {
            throw new CannotSend('it is larger than ' . self::MAX_BYTES . ' bytes');
        }
        return $body;
    }
}
