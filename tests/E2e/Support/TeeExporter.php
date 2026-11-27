<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e\Support;

use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\ScoreExporter;
use Lightit\Langfuse\Testing\LangfuseFake;

/**
 * Hands every batch, of observations or of scores, to both the fake and the real export, so one run
 * yields the fake's decoded shape and the read-back for the very same data.
 */
final readonly class TeeExporter implements Exporter, ScoreExporter
{
    public function __construct(
        private LangfuseFake $fake,
        private HttpExporter $http,
    ) {
    }

    public function export(array $spans): void
    {
        $this->fake->export($spans);
        $this->http->export($spans);
    }

    public function exportScores(array $scores): void
    {
        $this->fake->exportScores($scores);
        $this->http->exportScores($scores);
    }
}
