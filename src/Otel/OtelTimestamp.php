<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

/**
 * Nanosecond epoch timestamps must reach Langfuse as decimal strings built with integer maths.
 * A current nanosecond value is ~1.8e18, far past the 2^53 a float can hold exactly, so
 * `microtime(true) * 1e9` both loses precision and serializes as `1.78e+18`, which the receiver's
 * `BigInt()` throws on. `microtime()` without the float argument returns "fraction seconds" as
 * text, which is why it is parsed rather than the float overload used.
 */
final readonly class OtelTimestamp
{
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    private function __construct(
        private int $seconds,
        private int $nanoseconds,
    ) {
    }

    public static function now(): self
    {
        [$fraction, $seconds] = explode(' ', microtime());

        $nanoseconds = (int) round((float) $fraction * self::NANOSECONDS_PER_SECOND);

        return new self(
            (int) $seconds + intdiv($nanoseconds, self::NANOSECONDS_PER_SECOND),
            $nanoseconds % self::NANOSECONDS_PER_SECOND,
        );
    }

    public function toNanoString(): string
    {
        return sprintf('%d%09d', $this->seconds, $this->nanoseconds);
    }
}
