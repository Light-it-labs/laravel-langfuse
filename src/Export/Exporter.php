<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Lightit\Langfuse\Otel\OtelSpan;

/**
 * Where ended observations go once the tracer flushes them. Implementations must never throw:
 * telemetry can't be allowed to fail the work it describes.
 */
interface Exporter
{
    /**
     * @param list<OtelSpan> $spans
     */
    public function export(array $spans): void;
}
