<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Python SDK's `mask`: one function the app registers, run over each observation's input,
 * output and metadata before they're recorded. It fails closed, because a broken mask must never
 * leak what it was meant to hide: a mask that throws replaces the field with a fixed marker and the
 * call carries on. Whatever it returns is encodable, since the serializer never fails.
 *
 * Bound as a singleton, so a mask registered in a service provider outlives the per-request tracer.
 */
final class Masker
{
    public const FALLBACK = '<fully masked due to failed mask function>';

    /**
     * The key metadata that isn't a map is stored under; no PHP map key can collide with it.
     */
    public const WHOLE_METADATA = "\0";

    /** @var (Closure(mixed): mixed)|null */
    private Closure|null $mask = null;

    /**
     * @param callable(mixed): mixed|null $mask
     */
    public function using(callable|null $mask): void
    {
        $this->mask = $mask === null ? null : $mask(...);
    }

    public function isActive(): bool
    {
        return $this->mask !== null;
    }

    public function apply(mixed $data): mixed
    {
        if ($this->mask === null || $data === null) {
            return $data;
        }

        try {
            return ($this->mask)($data);
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }
    }

    /**
     * Metadata is masked as one value, as in Python. A map is kept per key, skipping null values so
     * they never erase an earlier one; anything else (a list, a string, the fallback marker) is
     * kept whole under `WHOLE_METADATA`, which the Python SDK sends as the bare metadata attribute.
     *
     * @return array<string, mixed>
     */
    public function applyToMetadata(mixed $metadata): array
    {
        $masked = $metadata === [] ? [] : $this->apply($metadata);

        if ($masked === null || $masked === []) {
            return [];
        }

        if (! is_array($masked) || array_is_list($masked)) {
            return [self::WHOLE_METADATA => $masked];
        }

        $kept = [];

        foreach ($masked as $key => $value) {
            if ($value !== null) {
                $kept[(string) $key] = $value;
            }
        }

        return $kept;
    }

    private function failed(Throwable $exception): string
    {
        // Only the class: the message may quote the very data the mask was meant to hide.
        Log::error('The Langfuse mask function failed, so the field was fully masked.', [
            'exception' => $exception::class,
        ]);

        return self::FALLBACK;
    }
}
