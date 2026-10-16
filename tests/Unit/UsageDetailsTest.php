<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Laravel\Ai\Providers\GeminiProvider;
use Laravel\Ai\Providers\OpenAiProvider;
use Laravel\Ai\Responses\Data\Usage;
use Lightit\Langfuse\Tracing\UsageDetails;
use ReflectionClass;

function providerStub(string $class): object
{
    return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

describe('usage details', function (): void {
    it('subtracts reasoning from output where the provider counts it inside', function (): void {
        // The OpenAI reasoning guide's example: 1186 output tokens, 1024 of them reasoning.
        $usage = new Usage(promptTokens: 75, completionTokens: 1186, reasoningTokens: 1024);

        expect(UsageDetails::from($usage, providerStub(OpenAiProvider::class)))->toBe([
            'input' => 75,
            'output' => 162,
            'output_reasoning' => 1024,
        ]);
    });

    it('keeps Gemini output as reported, since thoughts are counted apart', function (): void {
        $usage = new Usage(promptTokens: 96, completionTokens: 22, cacheReadInputTokens: 10, reasoningTokens: 40);

        expect(UsageDetails::from($usage, providerStub(GeminiProvider::class)))->toBe([
            'input' => 96,
            'input_cache_read' => 10,
            'output' => 22,
            'output_reasoning' => 40,
        ]);
    });

    it('reports cache writes and omits empty buckets and total', function (): void {
        $usage = new Usage(promptTokens: 12, completionTokens: 30, cacheWriteInputTokens: 248);

        expect(UsageDetails::from($usage))->toBe([
            'input' => 12,
            'input_cache_creation' => 248,
            'output' => 30,
        ]);
    });

    it('never reports negative output', function (): void {
        expect(UsageDetails::from(new Usage(completionTokens: 5, reasoningTokens: 9)))
            ->toBe(['output_reasoning' => 9]);
    });
});
