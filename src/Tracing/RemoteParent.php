<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Lightit\Langfuse\Otel\OtelIds;

/**
 * An observation open in another process, which work here continues: the Python SDK's
 * `trace_context`, plus the sampling verdict so both sides of a trace agree on recording it even
 * when their sample rates differ.
 */
final readonly class RemoteParent
{
    public function __construct(
        public string $traceId,
        public string $observationId,
        public bool $sampled,
    ) {
    }

    /**
     * @return array{traceId: string, observationId: string, sampled: bool}
     */
    public function toArray(): array
    {
        return [
            'traceId' => $this->traceId,
            'observationId' => $this->observationId,
            'sampled' => $this->sampled,
        ];
    }

    /**
     * Anything malformed yields null, so a tampered or outdated payload starts a fresh trace instead
     * of failing the job.
     */
    public static function fromArray(mixed $values): self|null
    {
        if (! is_array($values)) {
            return null;
        }

        $traceId = $values['traceId'] ?? null;
        $observationId = $values['observationId'] ?? null;
        $sampled = $values['sampled'] ?? null;

        if (! is_string($traceId) || ! OtelIds::isTraceId($traceId)
            || ! is_string($observationId) || ! OtelIds::isSpanId($observationId)
            || ! is_bool($sampled)) {
            return null;
        }

        return new self($traceId, $observationId, $sampled);
    }
}
