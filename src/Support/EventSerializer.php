<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Support;

use BackedEnum;
use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use SensitiveParameterValue;
use stdClass;
use Throwable;
use UnitEnum;

/**
 * A port of the Python SDK v5's `EventSerializer`: turns any value into JSON exactly as Python
 * would send its analogue, and never fails, so a value that JSON can't hold never costs the span
 * or the other fields it travels with. PHP strings are bytes, so an invalid UTF-8 string takes
 * Python's rule for undecodable `bytes`.
 */
final class EventSerializer
{
    private const int MAX_DEPTH = 20;

    private const int MAX_SAFE_INTEGER = 2 ** 53 - 1;

    private const int ENCODE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /** @var array<int, true> */
    private array $seen = [];

    private int $depth = 0;

    public static function encode(mixed $value): string
    {
        try {
            $encoded = json_encode(new self()->normalize($value), self::ENCODE_FLAGS | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $encoded = false;
        }

        return $encoded === false
            ? self::quote('<not serializable object of type: ' . self::typeName($value) . '>')
            : $encoded;
    }

    /**
     * Valid UTF-8 as it was, else with each ill-formed sequence replaced by U+FFFD, for the bare
     * strings (names, ids, messages) that carry no JSON value to stand in for them.
     */
    public static function scrub(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $decoded = json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));

        return is_string($decoded) ? $decoded : '';
    }

    /**
     * Python's `serialize_datetime`: ISO 8601 with `Z` for UTC, the offset otherwise, and no
     * fraction when the microseconds are zero.
     */
    public static function dateTime(DateTimeInterface $value): string
    {
        $micro = (int) $value->format('u');
        $zone = $value->getTimezone()->getName();
        $offset = in_array($zone, ['UTC', 'Z', '+00:00', 'Etc/UTC'], true) ? 'Z' : $value->format('P');

        return $value->format('Y-m-d\TH:i:s') . ($micro === 0 ? '' : sprintf('.%06d', $micro)) . $offset;
    }

    private function normalize(mixed $value): mixed
    {
        $this->depth++;

        try {
            return $this->normalizeInner($value);
        } catch (Throwable) {
            // Python returns this text already quoted, so it reads back with its quotes.
            return self::quote('<not serializable object of type: ' . self::typeName($value) . '>');
        } finally {
            $this->depth--;
        }
    }

    private function normalizeInner(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_bool($value) => $value,
            is_int($value) => abs($value) <= self::MAX_SAFE_INTEGER ? $value : (string) $value,
            is_float($value) => match (true) {
                is_nan($value) => 'NaN',
                is_infinite($value) => $value < 0 ? '-Infinity' : 'Infinity',
                default => $value,
            },
            is_string($value) => mb_check_encoding($value, 'UTF-8') ? $value : '<not serializable bytes>',
            $value instanceof SensitiveParameterValue => '<secret>',
            $value instanceof DateTimeInterface => self::dateTime($value),
            $value instanceof Throwable => self::shortName($value::class) . ': ' . $value->getMessage(),
            $value instanceof BackedEnum => $this->normalize($value->value),
            $value instanceof UnitEnum => $value->name,
            is_array($value) => $this->container($value, array_is_list($value) ? '<list>' : '<dict>'),
            is_object($value) => $this->object($value),
            default => '<' . get_debug_type($value) . '>',
        };
    }

    private function object(object $value): mixed
    {
        if ($value instanceof Generator) {
            return '<Generator>';
        }

        if ($this->depth >= self::MAX_DEPTH) {
            return '<' . self::shortName($value::class) . '>';
        }

        $id = spl_object_id($value);

        if (isset($this->seen[$id])) {
            return self::shortName($value::class);
        }

        $this->seen[$id] = true;

        try {
            return match (true) {
                $value instanceof JsonSerializable => $this->normalize($value->jsonSerialize()),
                $value instanceof Arrayable => $this->normalize($value->toArray()),
                default => $this->properties($value),
            };
        } finally {
            unset($this->seen[$id]);
        }
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>|string
     */
    private function container(array $value, string $placeholder): array|string
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return $placeholder;
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            $normalized[is_string($key) ? self::key($key) : $key] = $this->normalize($item);
        }

        return $normalized;
    }

    /**
     * A plain object as its public properties, always as a JSON object, as Python's `vars()`.
     */
    private function properties(object $value): stdClass
    {
        $properties = new stdClass();

        foreach (get_object_vars($value) as $key => $item) {
            $properties->{self::key($key)} = $this->normalize($item);
        }

        return $properties;
    }

    private static function key(string $key): string
    {
        return mb_check_encoding($key, 'UTF-8') ? $key : '<not serializable bytes>';
    }

    private static function quote(string $text): string
    {
        return '"' . $text . '"';
    }

    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    private static function typeName(mixed $value): string
    {
        return is_object($value) ? self::shortName($value::class) : get_debug_type($value);
    }
}
