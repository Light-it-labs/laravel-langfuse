<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;

/**
 * Maps laravel/ai's usage onto Langfuse's `usage_details`, where every key is a disjoint bucket
 * priced on its own and `total` is derived by Langfuse. laravel/ai 1.x reports every provider the
 * same way: input and output are totals, and cache reads, cache writes and reasoning are subsets of
 * them, so each subset is taken out of its total to keep it from being billed twice.
 */
final readonly class UsageDetails
{
    /**
     * @return array<string, int>
     */
    public static function from(Usage $usage): array
    {
        $cacheRead = $usage instanceof TextUsage ? $usage->cacheReadInputTokens ?? 0 : 0;
        $cacheWrite = $usage instanceof TextUsage ? $usage->cacheWriteInputTokens ?? 0 : 0;
        $reasoning = $usage instanceof TextUsage ? $usage->reasoningTokens ?? 0 : 0;

        $details = [
            'input' => max(0, $usage->inputTokens - $cacheRead - $cacheWrite),
            'input_cache_read' => $cacheRead,
            'input_cache_creation' => $cacheWrite,
            'output' => max(0, $usage->outputTokens - $reasoning),
            'output_reasoning' => $reasoning,
        ];

        return array_filter($details, static fn (int $tokens): bool => $tokens > 0);
    }
}
