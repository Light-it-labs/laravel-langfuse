<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\ExportPause;
use Lightit\Langfuse\Export\HttpExporter;

/**
 * A batch of scores in queue mode. The Python SDK's consumer thread gives up after three tries; a
 * queue can wait out a longer outage, so a batch Langfuse could not take is released and tried
 * again later, and dropped with an error only once its attempts run out. It never fails the queue.
 */
class ExportScoresJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Seconds before each further attempt, about four minutes in all.
     */
    public const array RELEASE_DELAYS = [10, 30, 60, 120];

    public int $tries = 5;

    /**
     * @param list<array<string, mixed>> $scores
     */
    public function __construct(public readonly array $scores)
    {
    }

    public function handle(HttpExporter $exporter, ExportPause $pause): void
    {
        // Inline on the sync connection there is no later attempt, so it is tried even while paused.
        $inline = $this->job === null || $this->job instanceof SyncJob;

        if (($inline || ! $pause->isPaused()) && $exporter->sendScores($this->scores)) {
            return;
        }

        $attempt = $this->attempts();

        if ($inline || $attempt >= $this->tries) {
            Log::error(sprintf('Langfuse could not take %d scores after %d attempt(s). Scores will be dropped.', count($this->scores), $attempt));

            return;
        }

        $this->release(self::RELEASE_DELAYS[$attempt - 1] ?? self::RELEASE_DELAYS[array_key_last(self::RELEASE_DELAYS)]);
    }
}
