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
