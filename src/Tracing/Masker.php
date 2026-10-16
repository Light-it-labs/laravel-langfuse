<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Python SDK's `mask`: one function the app registers, run over each observation's input,
 * output and metadata before they're recorded. It fails closed, because a broken mask must never
 * leak what it was meant to hide: a mask that throws, or returns something that can't be
 * JSON-encoded, replaces the field with a fixed marker and the call carries on.
 *
 * Bound as a singleton, so a mask registered in a service provider outlives the per-request tracer.
 */
final class Masker
{
    public const FALLBACK = '<fully masked due to failed mask function>';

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
            $masked = ($this->mask)($data);

            if (json_encode($masked) === false) {
                return $this->failed(new \JsonException(json_last_error_msg()));
            }

            return $masked;
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }
    }

    /**
     * Metadata is masked as one value, as in Python; when that fails each key keeps its name but
     * loses its value, so the shape of what was recorded stays visible.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function applyToMetadata(array $metadata): array
    {
        if ($this->mask === null || $metadata === []) {
            return $metadata;
        }

        $masked = $this->apply($metadata);

        if ($masked === self::FALLBACK) {
            return array_fill_keys(array_keys($metadata), self::FALLBACK);
        }

        if (! is_array($masked)) {
            return ['masked' => $masked];
        }

        $kept = [];

        foreach ($masked as $key => $value) {
            $kept[(string) $key] = $value;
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
