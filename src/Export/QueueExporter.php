<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Jobs\ExportScoresJob;
use Lightit\Langfuse\Jobs\ExportTracesJob;
use Lightit\Langfuse\Support\Settings;
use Throwable;

/**
 * `LANGFUSE_EXPORT=queue`: hands each batch to `ExportTracesJob`, and each batch of scores to
 * `ExportScoresJob`, on `langfuse.queue`. On the `sync` connection the job, and so the export,
 * runs inline.
 */
final readonly class QueueExporter implements Exporter, ScoreExporter
{
    public function __construct(
        private Dispatcher $dispatcher,
        private int|null $maxRequestBytes = null,
    ) {
    }

    public function export(array $spans): void
    {
        foreach ($spans as $span) {
            Settings::debug('Langfuse span queued for export.', $span->describe());
        }

        try {
            foreach (OtlpBatches::payloads($spans, $this->maxRequestBytes) as $payload) {
                $this->dispatcher->dispatch(
                    new ExportTracesJob($payload)->onQueue(Settings::text('langfuse.queue', 'default')),
                );
            }
        } catch (Throwable $exception) {
            Log::warning('Could not queue traces for Langfuse.', ['reason' => $exception->getMessage()]);
        }
    }

    public function exportScores(array $scores): void
    {
        try {
            foreach (ScoreBatches::batches($scores) as $batch) {
                $this->dispatcher->dispatch(
                    new ExportScoresJob($batch)->onQueue(Settings::text('langfuse.queue', 'default')),
                );
            }
        } catch (Throwable $exception) {
            Log::warning('Could not queue scores for Langfuse.', ['reason' => $exception->getMessage()]);
        }
    }
}
