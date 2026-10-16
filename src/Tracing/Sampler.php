<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

/**
 * OpenTelemetry's `TraceIdRatioBased`, which the Python SDK uses for `sample_rate`: keep a trace iff
 * the low 64 bits of its id, read as an unsigned integer, are below `round(rate * 2^64)`. Deciding
 * from the id alone means every observation of a trace, in any process or queued job, and in any
 * SDK sharing the rate, reaches the same verdict without passing it around.
 *
 * PHP integers are signed 64-bit, so both sides are compared as two 32-bit halves. `rate * 2^64` is
 * exact in a double, and halving it by powers of two keeps it exact.
 */
final readonly class Sampler
{
    private const TWO_POW_32 = 4_294_967_296.0;

    public static function keeps(string $traceId, float $rate): bool
    {
        if ($rate >= 1.0) {
            return true;
        }

        if ($rate <= 0.0) {
            return false;
        }

        $low64 = substr(str_pad($traceId, 32, '0', STR_PAD_LEFT), -16);
        $idHigh = (int) hexdec(substr($low64, 0, 8));
        $idLow = (int) hexdec(substr($low64, 8, 8));

        $bound = round($rate * self::TWO_POW_32 * self::TWO_POW_32);
        $boundHigh = (int) floor($bound / self::TWO_POW_32);
        $boundLow = (int) ($bound - $boundHigh * self::TWO_POW_32);

        return $idHigh < $boundHigh || ($idHigh === $boundHigh && $idLow < $boundLow);
    }
}
