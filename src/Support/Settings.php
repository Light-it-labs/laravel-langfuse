<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Reads the package's settings without ever throwing. Laravel's typed readers throw on a value of
 * the wrong type, which inside tracing would silently switch tracing off; a value the env can't
 * mean, like a sample rate of "abc", falls back to its default instead, with one warning per key and value.
 */
final class Settings
{
    private const int DEFAULT_SPAN_ATTRIBUTE_LIMIT = 128;

    public const float DEFAULT_TIMEOUT_SECONDS = 5.0;

    private const float MIN_TIMEOUT_SECONDS = 0.1;

    private const float MAX_TIMEOUT_SECONDS = 300.0;

    /**
     * The Python SDK's default `flush_at`.
     */
    public const int DEFAULT_FLUSH_AT = 512;

    /** @var array<string, true> */
    private static array $warned = [];

    public static function flag(string $key, bool $default): bool
    {
        $value = Config::get($key);

        return match (true) {
            is_bool($value) => $value,
            $value === null => $default,
            default => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? self::invalid($key, $value, $default),
        };
    }

    public static function text(string $key, string $default = ''): string
    {
        $value = Config::get($key);

        return match (true) {
            is_string($value) => $value,
            $value === null => $default,
            is_scalar($value) => (string) $value,
            default => self::invalid($key, $value, $default),
        };
    }

    public static function number(string $key, float $default, float $min = -INF, float $max = INF): float
    {
        $value = Config::get($key);

        if ($value === null || $value === '') {
            return $default;
        }

        if (! is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            return self::invalid($key, $value, $default);
        }

        return (float) $value;
    }

    /**
     * Seconds per call to Langfuse, retries included.
     */
    public static function timeout(): float
    {
        return self::number('langfuse.timeout', self::DEFAULT_TIMEOUT_SECONDS, self::MIN_TIMEOUT_SECONDS, self::MAX_TIMEOUT_SECONDS);
    }

    public static function flushAt(): float
    {
        return self::number('langfuse.flush_at', self::DEFAULT_FLUSH_AT, 1);
    }

    /**
     * A positive whole number written in digits, as the Python SDK reads its byte limits; anything
     * else, a float or "1e6" included, is the default.
     */
    public static function positiveInteger(string $key, int $default): int
    {
        $value = Config::get($key);
        $text = is_string($value) ? trim($value) : $value;

        return match (true) {
            $text === null, $text === '' => $default,
            is_int($text) && $text > 0 => $text,
            is_string($text) && ctype_digit($text) && (int) $text > 0 => (int) $text,
            default => self::invalid($key, $value, $default),
        };
    }

    /**
     * OpenTelemetry's span attribute limit, which the Python SDK trims metadata to:
     * `OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT`, else `OTEL_ATTRIBUTE_COUNT_LIMIT`, else 128. "unset" lifts
     * the limit (null). A value that isn't a non-negative integer warns and keeps 128, where Python
     * raises when the tracer provider starts.
     */
    public static function spanAttributeLimit(): int|null
    {
        $values = Config::get('langfuse.otel_span_attribute_count_limit');

        foreach (is_array($values) ? $values : [$values] as $value) {
            $text = is_string($value) ? strtolower(trim($value)) : $value;

            if ($text === null || $text === false || $text === '') {
                continue;
            }

            return match (true) {
                $text === 'unset' => null,
                is_int($text) && $text >= 0 => $text,
                is_string($text) && ctype_digit($text) => (int) $text,
                default => self::invalid('langfuse.otel_span_attribute_count_limit', $value, self::DEFAULT_SPAN_ATTRIBUTE_LIMIT),
            };
        }

        return self::DEFAULT_SPAN_ATTRIBUTE_LIMIT;
    }

    /**
     * `LANGFUSE_TRACING_ENVIRONMENT` as given, like the Python SDK; unset, Langfuse files the trace
     * under its own "default".
     */
    public static function environment(): string|null
    {
        $environment = Config::get('langfuse.environment');

        return is_string($environment) && $environment !== '' ? $environment : null;
    }

    public static function release(): string|null
    {
        $release = Config::get('langfuse.release');

        return is_string($release) && $release !== '' ? $release : null;
    }

    /**
     * Whether exports are gzipped: the first of the configured values that reads "gzip" or "none"
     * in any case decides, as in the Python SDK; an invalid value falls through to the next.
     */
    public static function gzip(): bool
    {
        $configured = Config::get('langfuse.otel_compression');

        foreach (is_array($configured) ? $configured : [$configured] as $value) {
            $value = is_string($value) ? strtolower(trim($value)) : null;

            if ($value === 'gzip' || $value === 'none') {
                return $value === 'gzip';
            }
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    public static function headers(string $key): array
    {
        $configured = Config::get($key);

        if (! is_array($configured)) {
            return $configured === null ? [] : self::invalid($key, $configured, []);
        }

        $headers = [];

        foreach ($configured as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[$name] = (string) $value;
            }
        }

        return $headers;
    }

    /**
     * `LANGFUSE_DEBUG`: the Python SDK's debug log lines, through the app's logger.
     *
     * @param array<string, mixed> $context
     */
    public static function debug(string $message, array $context = []): void
    {
        if (self::flag('langfuse.debug', false)) {
            Log::debug($message, $context);
        }
    }

    /**
     * @template TDefault
     *
     * @param TDefault $default
     *
     * @return TDefault
     */
    private static function invalid(string $key, mixed $value, mixed $default): mixed
    {
        $seen = $key . '=' . (is_scalar($value) ? (string) $value : get_debug_type($value));

        if (! isset(self::$warned[$seen])) {
            self::$warned[$seen] = true;
            Log::warning("Invalid Langfuse setting [{$key}]; using its default.", [
                'value' => is_scalar($value) ? $value : get_debug_type($value),
                'default' => $default,
            ]);
        }

        return $default;
    }
}
