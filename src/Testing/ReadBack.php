<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use stdClass;

/**
 * How Langfuse 4.88.0 stores what a span sends, as `/api/public/v2/observations` reads it back.
 * Verified against `docker/langfuse`; the E2e suite keeps these rules honest.
 *
 * @internal
 */
final readonly class ReadBack
{
    private const int MAX_SAFE_INTEGER = 2 ** 53 - 1;

    /**
     * Input and output are stored as sent and read back as strings. Like the Python SDK's test
     * helpers, only a value that starts with `{` or `[` is parsed back into structure.
     */
    public static function content(string|null $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $trimmed = ltrim($value);

        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * An observation's metadata as Langfuse stores it for the Python SDK's scope: each
     * `langfuse.observation.metadata.*` and `langfuse.trace.metadata.*` value JSON-decoded once,
     * nested maps flattened to dotted keys with a null leaf read back as an empty string, and a
     * trace key winning over an observation key of the same name.
     *
     * Since Langfuse 4.66 a value that decodes to a string which is itself JSON (`"42"`, `"true"`,
     * `'{"a":1}'`) is stored bare, so it reads back decoded a second time, as a leaf
     * (langfuse/langfuse#19076).
     *
     * @param array<string, string> $observationMetadata the raw JSON of each observation metadata key
     * @param array<string, string> $traceMetadata the raw JSON of each trace metadata key
     *
     * @return array<string, mixed>
     */
    public static function metadata(array $observationMetadata, array $traceMetadata): array
    {
        $stored = [];

        foreach ([...$observationMetadata, ...$traceMetadata] as $key => $json) {
            $decoded = json_decode($json);
            $stored[$key] = json_last_error() === JSON_ERROR_NONE ? self::bare($decoded) : $json;
        }

        return self::flatten($stored);
    }

    /**
     * A string that is itself JSON, decoded the way Langfuse stores it (as a leaf, never flattened).
     * An integer past JavaScript's safe range stays a string, as the encoder sent it to keep it exact.
     */
    private static function bare(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^-?\d+$/', $value) === 1 && abs((float) $value) > self::MAX_SAFE_INTEGER) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * Objects (kept apart from lists by decoding without `assoc`) spread into dotted keys, an
     * empty one leaving nothing; everything else is a leaf.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $path = $prefix . $key;

            if ($value instanceof stdClass) {
                $flat = [...$flat, ...self::flatten(get_object_vars($value), $path . '.')];

                continue;
            }

            $flat[$path] = $prefix !== '' && $value === null ? '' : self::integral(self::assoc($value));
        }

        return $flat;
    }

    private static function assoc(mixed $value): mixed
    {
        return match (true) {
            $value instanceof stdClass => array_map(self::assoc(...), get_object_vars($value)),
            is_array($value) => array_map(self::assoc(...), $value),
            default => $value,
        };
    }

    /**
     * The bare `langfuse.observation.metadata` attribute as Langfuse spreads it into keys: a JSON
     * list or map gives one key per entry, a null entry reading back as an empty string; anything
     * else is dropped.
     *
     * @return array<string, string> the raw JSON of each key, as `metadata()` takes it
     */
    public static function wholeMetadata(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        if (! is_array($decoded)) {
            return [];
        }

        $keys = [];

        foreach ($decoded as $key => $item) {
            $keys[(string) $key] = (string) json_encode($item ?? '', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        return $keys;
    }

    /**
     * Model parameters read back with strings and numbers as sent and anything else (a list, a
     * map, a boolean) re-encoded as a JSON string.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    public static function modelParameters(array $parameters): array
    {
        $stored = [];

        foreach ($parameters as $key => $value) {
            $stored[(string) $key] = is_string($value) || is_int($value) || is_float($value)
                ? $value
                : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $stored;
    }

    /**
     * Usage reads back with a `total` Langfuse adds as the sum of the other keys when none was sent.
     *
     * @param array<array-key, mixed> $usage
     *
     * @return array<string, int>
     */
    public static function usage(array $usage): array
    {
        $stored = [];

        foreach ($usage as $key => $value) {
            $stored[(string) $key] = is_numeric($value) ? (int) $value : 0;
        }

        if ($stored !== [] && ! array_key_exists('total', $stored)) {
            $stored['total'] = array_sum($stored);
        }

        return $stored;
    }

    /**
     * Langfuse's JavaScript side keeps no distinction between `2.0` and `2`.
     */
    private static function integral(mixed $value): mixed
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 53) {
            return (int) $value;
        }

        if (is_array($value)) {
            return array_map(self::integral(...), $value);
        }

        return $value;
    }
}
