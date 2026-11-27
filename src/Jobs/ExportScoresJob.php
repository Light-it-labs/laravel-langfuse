<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\ScoreBatchSender;

/**
 * A batch of scores in queue mode. Encrypted, because a score's comment and metadata are sent
 * unmasked and would otherwise sit in the queue and in failed_jobs in clear text. A batch
 * Langfuse could not take is released and tried again, then dropped with an error once its
 * attempts run out; it never fails the queue.
 */
class ExportScoresJob implements ShouldQueue, ShouldBeEncrypted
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

    public function handle(ScoreBatchSender $sender): void
    {
        if ($sender->sendScores($this->scores)) {
            return;
        }

        $attempt = $this->attempts();

        // On the sync connection there is no later attempt to release to.
        if ($this->job === null || $this->job instanceof SyncJob || $attempt >= $this->tries) {
            Log::error(sprintf('Langfuse could not take %d scores after %d attempt(s). Scores will be dropped.', count($this->scores), $attempt));

            return;
        }

        $this->release(self::RELEASE_DELAYS[$attempt - 1] ?? self::RELEASE_DELAYS[array_key_last(self::RELEASE_DELAYS)]);
    }
}
