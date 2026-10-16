<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Laravel\Ai\Providers\GeminiProvider;
use Laravel\Ai\Responses\Data\Usage;

/**
 * Maps laravel/ai's `Usage` onto Langfuse's `usage_details`, where every key is a disjoint bucket
 * priced on its own and `total` is derived by Langfuse. laravel/ai already reports input buckets
 * disjointly, but output follows each provider: OpenAI-shaped gateways count reasoning inside
 * `completionTokens` while Gemini counts thoughts apart, so reasoning is subtracted everywhere but
 * Gemini to keep it from being billed twice. Anthropic reports no reasoning, so subtracting is a
 * no-op there.
 */
final readonly class UsageDetails
{
    /**
     * @return array<string, int>
     */
    public static function from(Usage $usage, object|null $provider = null): array
    {
        $reasoningInOutput = ! $provider instanceof GeminiProvider;

        $details = [
            'input' => $usage->promptTokens,
            'input_cache_read' => $usage->cacheReadInputTokens,
            'input_cache_creation' => $usage->cacheWriteInputTokens,
            'output' => $reasoningInOutput
                ? max(0, $usage->completionTokens - $usage->reasoningTokens)
                : $usage->completionTokens,
            'output_reasoning' => $usage->reasoningTokens,
        ];

        return array_filter($details, static fn (int $tokens): bool => $tokens > 0);
    }
}
