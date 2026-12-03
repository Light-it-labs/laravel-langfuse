<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `langfuse.ca_cert` as the CA file Guzzle's `verify` option takes, for a Langfuse behind a
 * private CA. The setting holds PEM content or a path; content is written once to the temp dir,
 * since an env var (from a secrets manager, say) can't carry a file.
 */
final class CaBundle
{
    /** @var array<string, true> */
    private static array $warned = [];

    public static function path(): string|null
    {
        $value = trim(Settings::text('langfuse.ca_cert'));

        if ($value === '') {
            return null;
        }

        return str_contains($value, '-----BEGIN ') ? self::written($value) : self::readable($value);
    }

    private static function written(string $pem): string|null
    {
        $path = sys_get_temp_dir() . '/langfuse-ca-' . hash('sha256', $pem) . '.pem';

        try {
            if (! is_file($path) || file_get_contents($path) !== $pem . "\n") {
                $temporary = tempnam(sys_get_temp_dir(), 'langfuse-ca-');

                if ($temporary === false || file_put_contents($temporary, $pem . "\n") === false || ! rename($temporary, $path)) {
                    return self::unusable('it could not be written to the temp directory');
                }
            }
        } catch (Throwable) {
            return self::unusable('it could not be written to the temp directory');
        }

        return $path;
    }

    private static function readable(string $path): string|null
    {
        return is_file($path) && is_readable($path) ? $path : self::unusable("no readable file at {$path}");
    }

    private static function unusable(string $reason): null
    {
        if (! isset(self::$warned[$reason])) {
            self::$warned[$reason] = true;
            Log::warning("Langfuse CA certificate [langfuse.ca_cert] ignored: {$reason}; using the system CA list.");
        }

        return null;
    }
}
