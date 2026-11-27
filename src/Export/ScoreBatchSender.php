<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

/**
 * Sends one batch of scores to Langfuse now, for `ExportScoresJob`.
 */
interface ScoreBatchSender
{
    /**
     * @param list<array<string, mixed>> $batch
     *
     * @return bool false when Langfuse could not take the batch and a later attempt may succeed
     */
    public function sendScores(array $batch): bool;
}
