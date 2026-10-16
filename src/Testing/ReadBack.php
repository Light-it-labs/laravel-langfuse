<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;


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
     * An observation's metadata as Langfuse stores it: each `langfuse.observation.metadata.*` and
     * `langfuse.trace.metadata.*` value JSON-decoded once and never flattened, with a trace key
     * winning over an observation key of the same name.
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
            $decoded = json_decode($json, true);
            $stored[$key] = json_last_error() === JSON_ERROR_NONE ? self::integral($decoded) : $json;
        }

        return $stored;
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
