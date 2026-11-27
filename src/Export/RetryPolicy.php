<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

/**
 * How `HttpExporter` retries a batch: which answers are worth another try, how long to wait
 * before retry n (2^n seconds, jittered), and whether Retry-After overrides that wait.
 */
final readonly class RetryPolicy
{
    /**
     * @param list<int>|null $retryableStatuses null means 429 and any 5xx
     * @param float|null $jitter the ± fraction of each wait; null means full jitter, anywhere from 0 to the wait
     */
    private function __construct(
        public int $maxTries,
        private int $maxSuccessStatus,
        private array|null $retryableStatuses,
        private float|null $jitter,
        public bool $honoursRetryAfter,
    ) {
    }

    /**
     * OpenTelemetry's OTLP HTTP exporter, which the Python SDK exports spans with.
     */
    public static function spans(): self
    {
        return new self(
            maxTries: 6,
            maxSuccessStatus: 399,
            retryableStatuses: [429, 502, 503, 504],
            jitter: 0.2,
            honoursRetryAfter: true,
        );
    }

    /**
     * The Python SDK's score consumer: `backoff.expo` with its default full jitter, `max_tries=3`.
     */
    public static function scores(): self
    {
        return new self(
            maxTries: 3,
            maxSuccessStatus: 299,
            retryableStatuses: null,
            jitter: null,
            honoursRetryAfter: false,
        );
    }

    public function isSuccess(int $status): bool
    {
        return $status >= 200 && $status <= $this->maxSuccessStatus;
    }

    public function isRetryable(int $status): bool
    {
        return $this->retryableStatuses === null
            ? $status === 429 || $status >= 500
            : in_array($status, $this->retryableStatuses, true);
    }

    /**
     * Seconds to wait before retry number `$retry`, counted from 0.
     */
    public function backoff(int $retry): float
    {
        $wait = 2 ** $retry;

        return $this->jitter === null
            ? $wait * self::random()
            : $wait * (1 - $this->jitter + self::random() * 2 * $this->jitter);
    }

    private static function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }
}
