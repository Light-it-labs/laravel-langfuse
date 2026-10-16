<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Throwable;

/**
 * Sends one batch to Langfuse's OTLP endpoint in the calling process.
 */
final readonly class HttpExporter implements Exporter
{
    public function __construct(
        private LangfuseConnector $connector,
    ) {
    }

    public function export(array $spans): void
    {
        if ($spans === []) {
            return;
        }

        try {
            $this->connector->send(new ExportTracesRequest(
                OtelTracePayload::wrap($spans, Config::string('app.name')),
            ));
        } catch (Throwable $exception) {
            // A lost batch is never observable downstream either way, so it must not fail the app.
            Log::warning('Could not export traces to Langfuse.', ['reason' => $exception->getMessage()]);
        }
    }
}
