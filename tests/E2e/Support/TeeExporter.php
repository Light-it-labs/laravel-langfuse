<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e\Support;

use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Testing\LangfuseFake;

/**
 * Hands every batch to both the fake and the real export, so one run yields the fake's decoded
 * shape and the read-back for the very same observations.
 */
final readonly class TeeExporter implements Exporter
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
}
