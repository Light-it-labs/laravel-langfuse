<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

/**
 * Where scores go once the tracer flushes them. Kept apart from `Exporter` so an exporter written
 * for observations alone keeps working. Implementations must never throw.
 */
interface ScoreExporter
{
    /**
     * @param list<array<string, mixed>> $scores request bodies of `POST /api/public/scores`, keyed by API field names
     */
    public function exportScores(array $scores): void;
}
