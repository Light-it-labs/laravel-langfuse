<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;

/**
 * Maps laravel/ai's usage onto Langfuse's `usage_details` with the keys a Python SDK OpenAI call
 * ends up with, zeros included. Every key but `total` is a disjoint bucket priced on its own.
 * laravel/ai 1.x reports every provider the same way: input and output are totals, and cache
 * reads, cache writes and reasoning are subsets of them, so each subset is taken out of its total
 * to keep it from being billed twice. Python's OpenAI path has no cache-write counter, so writes
 * keep the alias Langfuse prices them by, and only when there are some, so an OpenAI call reads
 * back with exactly Python's keys.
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

        return [
            'input' => max(0, $usage->inputTokens - $cacheRead - $cacheWrite),
            'input_cached_tokens' => $cacheRead,
            ...($cacheWrite > 0 ? ['input_cache_creation' => $cacheWrite] : []),
            'output' => max(0, $usage->outputTokens - $reasoning),
            'output_reasoning_tokens' => $reasoning,
            'total' => $usage->inputTokens + $usage->outputTokens,
        ];
    }
}
