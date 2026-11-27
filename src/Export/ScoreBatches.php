<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Requests\CreateScoresRequest;
use Throwable;

/**
 * Splits scores into request bodies the way the Python SDK's `ScoreConsumer` does: at most 15 per
 * request and at most the endpoint's 1 MB body limit, in order, dropping only a score that could
 * never fit.
 */
final class ScoreBatches
{
    public const int MAX_SCORES = 15;

    /**
     * `POST /api/public/scores` keeps Next.js's default body limit.
     */
    public const int MAX_REQUEST_BYTES = 1_000_000;

    /**
     * @param list<array<string, mixed>> $scores
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function batches(array $scores, int $maxScores = self::MAX_SCORES, int $maxBytes = self::MAX_REQUEST_BYTES): array
    {
        $batches = [];
        $batch = [];
        $size = 2;

        foreach ($scores as $score) {
            try {
                $bytes = strlen(CreateScoresRequest::encode($score));
            } catch (Throwable $exception) {
                Log::error('Data error: Failed to serialize score. Score will be dropped.', ['reason' => $exception->getMessage()]);

                continue;
            }

            if ($bytes + 2 > $maxBytes) {
                Log::error(sprintf(
                    'Data error: Score name=%s is %d bytes, which exceeds the request limit of %d bytes. Score will be dropped.',
                    is_string($score['name'] ?? null) ? $score['name'] : '',
                    $bytes,
                    $maxBytes,
                ));

                continue;
            }

            if ($batch !== [] && (count($batch) >= $maxScores || $size + 1 + $bytes > $maxBytes)) {
                $batches[] = $batch;
                $batch = [];
                $size = 2;
            }

            $size += ($batch === [] ? 0 : 1) + $bytes;
            $batch[] = $score;
        }

        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }
}
