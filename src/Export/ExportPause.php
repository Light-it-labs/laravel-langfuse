<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A circuit breaker for the export. PHP has no background thread to absorb a slow Langfuse, so
 * every unit of work would otherwise wait out the timeout while Langfuse is unhealthy. After a
 * failed export, exports are skipped for `langfuse.export_pause_seconds`, shared through the cache
 * so every process backs off, and kept in memory too in case the cache is the thing failing.
 */
final class ExportPause
{
    private const string CACHE_KEY = 'langfuse:export:paused-until';

    private float $pausedUntil = 0.0;

    private float $reportedPauseUntil = 0.0;

    public function isPaused(): bool
    {
        $now = self::now();

        if ($this->pausedUntil > $now) {
            return true;
        }

        try {
            $shared = Cache::get(self::CACHE_KEY);
        } catch (Throwable) {
            return false;
        }

        if (is_numeric($shared) && (float) $shared > $now) {
            $this->pausedUntil = (float) $shared;

            return true;
        }

        return false;
    }

    public function pause(): void
    {
        $seconds = Config::get('langfuse.export_pause_seconds');
        $seconds = is_numeric($seconds) ? (float) $seconds : 30.0;

        if ($seconds <= 0) {
            return;
        }

        $this->pausedUntil = self::now() + $seconds;

        try {
            Cache::put(self::CACHE_KEY, $this->pausedUntil, (int) ceil($seconds));
        } catch (Throwable) {
            // The in-memory pause still protects this process.
        }
    }

    /**
     * One warning per pause, so a long outage doesn't flood the log with one line per batch.
     */
    public function reportSkipped(int $spans): void
    {
        if ($this->reportedPauseUntil === $this->pausedUntil) {
            return;
        }

        $this->reportedPauseUntil = $this->pausedUntil;

        Log::warning('Langfuse export is paused after a failure; dropping observations until it resumes.', [
            'dropped' => $spans,
            'resumes_at' => Date::createFromTimestamp($this->pausedUntil)->toIso8601String(),
        ]);
    }

    private static function now(): float
    {
        return Date::now()->getPreciseTimestamp(3) / 1000;
    }
}
