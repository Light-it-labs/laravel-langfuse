<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use stdClass;

/**
 * How Langfuse 4.59.0 stores what a span sends, as `/api/public/v2/observations` reads it back.
 * Verified against `docker/langfuse`; the E2e suite keeps these rules honest.
 *
 * @internal
 */
final readonly class ReadBack
{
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
     * An observation's metadata as Langfuse stores it:
     *
     * - the observation's JSON blob is flattened, nested objects becoming dotted keys; lists are
     *   kept whole, an empty object disappears, a null becomes an empty string and a string that
     *   parses as JSON is stored parsed (`"5"` reads back as `5`);
     * - each trace metadata value is JSON-decoded once and never flattened;
     * - a trace key wins over an observation key of the same name.
     *
     * @param array<string, string> $traceMetadata the raw JSON of each `langfuse.trace.metadata.*` key
     *
     * @return array<string, mixed>
     */
    public static function metadata(string|null $observationMetadata, array $traceMetadata): array
    {
        $flat = [];

        if ($observationMetadata !== null) {
            $decoded = json_decode($observationMetadata);

            if ($decoded instanceof stdClass) {
                self::flatten($decoded, '', $flat);
            } elseif (json_last_error() === JSON_ERROR_NONE) {
                $flat['metadata'] = self::leaf($decoded);
            }
        }

        foreach ($traceMetadata as $key => $json) {
            $decoded = json_decode($json, true);
            $flat[$key] = json_last_error() === JSON_ERROR_NONE ? self::integral($decoded) : $json;
        }

        return $flat;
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
     * @param array<string, mixed> $flat
     */
    private static function flatten(stdClass $object, string $prefix, array &$flat): void
    {
        foreach (get_object_vars($object) as $key => $value) {
            $path = $prefix . $key;

            if ($value instanceof stdClass) {
                self::flatten($value, $path . '.', $flat);

                continue;
            }

            $flat[$path] = self::leaf($value);
        }
    }

    private static function leaf(mixed $value): mixed
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            $parsed = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? self::integral($parsed) : $value;
        }

        return self::integral(self::toArrays($value));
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

    private static function toArrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::toArrays(...), $value) : $value;
    }
}
