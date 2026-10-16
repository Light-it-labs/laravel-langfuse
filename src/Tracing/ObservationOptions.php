<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Otel\OtelTimestamp;

/**
 * @internal Reads the loosely typed options the public API takes, as Python accepts plain strings
 * for types and levels and a `datetime` for times. An unknown value is dropped with a warning,
 * never thrown.
 */
final class ObservationOptions
{
    /**
     * Python's `@observe` and `start_as_current_observation` can't record an event, so there it
     * falls back to a span as an unknown type does.
     */
    public static function type(ObservationType|string $as, bool $allowEvent = true): ObservationType
    {
        $type = $as instanceof ObservationType ? $as : ObservationType::tryFrom($as);
        $label = $as instanceof ObservationType ? $as->value : $as;

        if ($type === null || (! $allowEvent && $type === ObservationType::Event)) {
            Log::warning("Unknown Langfuse observation type [{$label}]; recorded as a span.");

            return ObservationType::Span;
        }

        return $type;
    }

    public static function level(ObservationLevel|string|null $level): ObservationLevel|null
    {
        if ($level === null || $level instanceof ObservationLevel) {
            return $level;
        }

        $parsed = ObservationLevel::tryFrom($level);

        if ($parsed === null) {
            Log::warning("Unknown Langfuse observation level [{$level}]; ignored.");
        }

        return $parsed;
    }

    public static function timestamp(DateTimeInterface|OtelTimestamp|null $time): OtelTimestamp|null
    {
        if (! $time instanceof DateTimeInterface) {
            return $time;
        }

        return OtelTimestamp::fromNanoString($time->format('U') . $time->format('u') . '000');
    }
}
