<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Jobs\ExportTracesJob;
use Throwable;

/**
 * `LANGFUSE_EXPORT=queue`: hands each batch to `ExportTracesJob` on `langfuse.queue`. On the `sync`
 * connection the job, and so the export, runs inline.
 */
final readonly class QueueExporter implements Exporter
{
    public function __construct(
        private Dispatcher $dispatcher,
        private int $maxRequestBytes = OtlpBatches::MAX_REQUEST_BYTES,
    ) {
    }

    public function export(array $spans): void
    {
        try {
            foreach (OtlpBatches::payloads($spans, $this->maxRequestBytes) as $payload) {
                $this->dispatcher->dispatch(
                    new ExportTracesJob($payload)->onQueue(Config::string('langfuse.queue')),
                );
            }
        } catch (Throwable $exception) {
            Log::warning('Could not queue traces for Langfuse.', ['reason' => $exception->getMessage()]);
        }
    }
}
