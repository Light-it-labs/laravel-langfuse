<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

/**
 * A generation span between laravel/ai opening the prompt and the provider answering it, held
 * against the invocation id the events carry.
 */
final class PendingGeneration
{
    /**
     * @param array<string, string|int|float|bool|array<int, string>> $attributes
     */
    public function __construct(
        public readonly string $spanId,
        public readonly string $name,
        public readonly OtelTimestamp $startedAt,
        public array $attributes = [],
    ) {
    }
}
