<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Lightit\Langfuse\Listeners\AgentPayload;

function step(string $text, TextUsage $usage, string $reasoning = '', array|null $raw = null): StepResponse
{
    $step = new StepResponse($text, [], FinishReason::Stop, $usage, new Meta('openai', 'gpt-5-nano'), reasoning: $reasoning);

    return $raw === null ? $step : $step->withRawResponse(new Response(new Psr7Response(200, [], (string) json_encode($raw))));
}

describe('step output', function (): void {
    it('stays plain text when the model neither reasoned nor called tools', function (): void {
        expect(AgentPayload::stepOutput(step('OK', new TextUsage(29, 1))))->toBe('OK');
    });

    it('carries the reasoning text when the provider returned it', function (): void {
        expect(AgentPayload::stepOutput(step('OK', new TextUsage(29, 116, reasoningTokens: 64), 'The user wants one word.')))
            ->toBe(['role' => 'assistant', 'reasoning' => 'The user wants one word.', 'content' => 'OK']);
    });

    it('keeps an empty reasoning block when only reasoning tokens were reported', function (): void {
        expect(AgentPayload::stepOutput(step('', new TextUsage(28, 192, reasoningTokens: 192))))
            ->toBe(['role' => 'assistant', 'reasoning' => '', 'content' => '']);
    });

    it('records an OpenAI Responses call as its output items, as the Python SDK does, without the encrypted reasoning', function (): void {
        $raw = [
            'object' => 'response',
            'output' => [
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [['type' => 'summary_text', 'text' => 'One word.']], 'encrypted_content' => 'opaque'],
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]],
            ],
        ];

        expect(AgentPayload::stepOutput(step('OK', new TextUsage(29, 116, reasoningTokens: 64), 'One word.', $raw)))->toBe([
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [['type' => 'summary_text', 'text' => 'One word.']]],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]],
        ]);
    });

    it('records a single Responses output item on its own, as the Python SDK does', function (): void {
        $raw = ['object' => 'response', 'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]]]];

        expect(AgentPayload::stepOutput(step('OK', new TextUsage(29, 1), raw: $raw)))
            ->toBe(['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]]);
    });
});

describe('model parameters', function (): void {
    it('flattens the Responses API reasoning and text options as the Python SDK does', function (): void {
        $options = new TextGenerationOptions(maxTokens: 200, providerOptions: [
            'reasoning' => ['effort' => 'low', 'summary' => 'auto'],
            'text' => ['verbosity' => 'low'],
            'service_tier' => 'flex',
        ]);

        expect(AgentPayload::modelParameters($options, 'openai'))->toBe([
            'max_tokens' => 200,
            'service_tier' => 'flex',
            'reasoning_effort' => 'low',
            'reasoning_summary' => 'auto',
            'verbosity' => 'low',
        ]);
    });
});
