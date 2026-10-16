<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Lightit\Langfuse\Tracing\UsageDetails;

describe('usage details', function (): void {
    it('uses the Python OpenAI integration\'s keys, taking reasoning out of the output so it is billed once', function (): void {
        // The OpenAI reasoning guide's example: 1186 output tokens, 1024 of them reasoning.
        $usage = new TextUsage(inputTokens: 75, outputTokens: 1186, cacheReadInputTokens: 0, reasoningTokens: 1024);

        expect(UsageDetails::from($usage))->toBe([
            'input' => 75,
            'input_cached_tokens' => 0,
            'output' => 162,
            'output_reasoning_tokens' => 1024,
            'total' => 1261,
        ]);
    });

    it('takes cache reads and writes out of the input, keeping Langfuse\'s priced alias for writes', function (): void {
        // Anthropic's prompt-caching example: 248 written, 100 read, 12 neither.
        $usage = new TextUsage(inputTokens: 360, outputTokens: 30, cacheReadInputTokens: 100, cacheWriteInputTokens: 248);

        expect(UsageDetails::from($usage))->toBe([
            'input' => 12,
            'input_cached_tokens' => 100,
            'input_cache_creation' => 248,
            'output' => 30,
            'output_reasoning_tokens' => 0,
            'total' => 390,
        ]);
    });

    it('keeps Python\'s zero buckets and the total, and cache writes only when there are some', function (): void {
        expect(UsageDetails::from(new TextUsage(inputTokens: 12, outputTokens: 30)))
            ->toBe(['input' => 12, 'input_cached_tokens' => 0, 'output' => 30, 'output_reasoning_tokens' => 0, 'total' => 42])
            ->and(UsageDetails::from(new TextUsage(inputTokens: 12, outputTokens: 30, cacheWriteInputTokens: 0)))
            ->not->toHaveKey('input_cache_creation');
    });

    it('accepts plain usage without subsets', function (): void {
        expect(UsageDetails::from(new Usage(inputTokens: 5, outputTokens: 7)))
            ->toBe(['input' => 5, 'input_cached_tokens' => 0, 'output' => 7, 'output_reasoning_tokens' => 0, 'total' => 12]);
    });

    it('never reports negative buckets', function (): void {
        expect(UsageDetails::from(new TextUsage(inputTokens: 1, outputTokens: 5, cacheReadInputTokens: 3, reasoningTokens: 9)))
            ->toBe(['input' => 0, 'input_cached_tokens' => 3, 'output' => 0, 'output_reasoning_tokens' => 9, 'total' => 6]);
    });
});
