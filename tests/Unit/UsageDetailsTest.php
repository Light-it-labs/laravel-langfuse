<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Lightit\Langfuse\Tracing\UsageDetails;

describe('usage details', function (): void {
    it('takes reasoning out of the output total, so it is billed once', function (): void {
        // The OpenAI reasoning guide's example: 1186 output tokens, 1024 of them reasoning.
        $usage = new TextUsage(inputTokens: 75, outputTokens: 1186, reasoningTokens: 1024);

        expect(UsageDetails::from($usage))->toBe([
            'input' => 75,
            'output' => 162,
            'output_reasoning' => 1024,
        ]);
    });

    it('takes cache reads and writes out of the input total', function (): void {
        // Anthropic's prompt-caching example: 248 written, 100 read, 12 neither.
        $usage = new TextUsage(inputTokens: 360, outputTokens: 30, cacheReadInputTokens: 100, cacheWriteInputTokens: 248);

        expect(UsageDetails::from($usage))->toBe([
            'input' => 12,
            'input_cache_read' => 100,
            'input_cache_creation' => 248,
            'output' => 30,
        ]);
    });

    it('treats unreported subsets as none and omits empty buckets and total', function (): void {
        expect(UsageDetails::from(new TextUsage(inputTokens: 12, outputTokens: 30)))
            ->toBe(['input' => 12, 'output' => 30]);
    });

    it('accepts plain usage without subsets', function (): void {
        expect(UsageDetails::from(new Usage(inputTokens: 5, outputTokens: 7)))
            ->toBe(['input' => 5, 'output' => 7]);
    });

    it('never reports negative buckets', function (): void {
        expect(UsageDetails::from(new TextUsage(inputTokens: 1, outputTokens: 5, cacheReadInputTokens: 3, reasoningTokens: 9)))
            ->toBe(['input_cache_read' => 3, 'output_reasoning' => 9]);
    });
});
