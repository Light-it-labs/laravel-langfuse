<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Lightit\Langfuse\Listeners\GenerationPayload;
use Lightit\Langfuse\Listeners\WireApi;

/**
 * @param list<ToolCall> $toolCalls
 * @param array<string, mixed>|null $raw
 * @param list<array<string, mixed>> $replayBlocks
 */
function stepResponse(
    string $text = '',
    array $toolCalls = [],
    TextUsage|null $usage = null,
    string $reasoning = '',
    array|null $raw = null,
    array $replayBlocks = [],
    FinishReason $finishReason = FinishReason::Stop,
): StepResponse {
    $step = new StepResponse($text, $toolCalls, $finishReason, $usage ?? new TextUsage(29, 1), new Meta('openai', 'gpt-5-nano'), replayBlocks: $replayBlocks, reasoning: $reasoning);

    return $raw === null ? $step : $step->withRawResponse(new Response(new Psr7Response(200, [], (string) json_encode($raw))));
}

describe('name', function (): void {
    it('is Python\'s for OpenAI and Azure, and names the provider elsewhere', function (string $driver, string $name): void {
        expect(GenerationPayload::name($driver))->toBe($name);
    })->with([
        ['openai', 'OpenAI-generation'],
        ['azure', 'OpenAI-generation'],
        ['anthropic', 'Anthropic-generation'],
        ['gemini', 'Gemini-generation'],
        ['openrouter', 'OpenRouter-generation'],
        ['xai', 'xAI-generation'],
    ]);
});

describe('request body', function (): void {
    it('is the JSON a POST sent for the step\'s model, and nothing else', function (): void {
        $request = static fn (string $method, string $body): Request => new Request(new Psr7Request($method, 'https://api.openai.com/v1/responses', [], $body));

        expect(GenerationPayload::requestBody($request('POST', '{"model":"gpt-5","input":[]}'), 'gpt-5'))->toBe(['model' => 'gpt-5', 'input' => []])
            ->and(GenerationPayload::requestBody($request('POST', '{"model":"gpt-4o"}'), 'gpt-5'))->toBeNull()
            ->and(GenerationPayload::requestBody($request('GET', '{"model":"gpt-5"}'), 'gpt-5'))->toBeNull()
            ->and(GenerationPayload::requestBody($request('POST', 'model=gpt-5'), 'gpt-5'))->toBeNull()
            ->and(GenerationPayload::requestBody($request('POST', '"gpt-5"'), 'gpt-5'))->toBeNull();
    });
});

describe('input', function (): void {
    it('ports _extract_responses_prompt', function (array $body, mixed $prompt): void {
        expect(GenerationPayload::input(WireApi::Responses, $body))->toBe($prompt);
    })->with([
        'input alone' => [['model' => 'm', 'input' => [['role' => 'user', 'content' => 'Hi']], 'store' => false], [['role' => 'user', 'content' => 'Hi']]],
        'a string input after instructions' => [['instructions' => 'Be brief.', 'input' => 'Hi'], [['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => 'Hi']]],
        'list input after instructions' => [['instructions' => 'Be brief.', 'input' => [['role' => 'user', 'content' => 'Hi']]], [['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => 'Hi']]],
        'instructions alone, with tools' => [['instructions' => 'Be brief.', 'tools' => [['type' => 'web_search']]], ['instructions' => 'Be brief.', 'tools' => [['type' => 'web_search']]]],
        'tools beside the input, text and reasoning left out' => [
            ['input' => [], 'tools' => [['type' => 'function', 'name' => 'f']], 'tool_choice' => 'auto', 'parallel_tool_calls' => false, 'text' => ['format' => []], 'reasoning' => ['effort' => 'low']],
            ['input' => [], 'tools' => [['type' => 'function', 'name' => 'f']], 'tool_choice' => 'auto', 'parallel_tool_calls' => false],
        ],
        'only tools' => [['tools' => [['type' => 'function', 'name' => 'f']]], ['tools' => [['type' => 'function', 'name' => 'f']]]],
    ]);

    it('ports _extract_chat_prompt, which leaves tool_choice and response_format out', function (): void {
        $messages = [['role' => 'user', 'content' => 'Hi']];
        $tools = [['type' => 'function', 'function' => ['name' => 'f']]];

        expect(GenerationPayload::input(WireApi::ChatCompletions, ['messages' => $messages, 'response_format' => []]))->toBe($messages)
            ->and(GenerationPayload::input(WireApi::ChatCompletions, ['messages' => $messages, 'tools' => $tools, 'tool_choice' => 'auto']))
            ->toBe(['tools' => $tools, 'messages' => $messages]);
    });

    it('describes inlined files instead of carrying their bytes, for every provider\'s shape', function (): void {
        $base64 = base64_encode('synthetic-bytes');

        expect(GenerationPayload::input(WireApi::Responses, ['input' => [['role' => 'user', 'content' => [
            ['type' => 'input_image', 'image_url' => "data:image/png;base64,{$base64}"],
            ['type' => 'input_file', 'filename' => 'a.pdf', 'file_data' => "data:application/pdf;base64,{$base64}"],
            ['type' => 'input_image', 'image_url' => 'https://example.test/a.png'],
        ]]]]))->toBe([['role' => 'user', 'content' => [
            ['type' => 'input_image', 'image_url' => '[image/png, 15 bytes]'],
            ['type' => 'input_file', 'filename' => 'a.pdf', 'file_data' => '[application/pdf, 15 bytes]'],
            ['type' => 'input_image', 'image_url' => 'https://example.test/a.png'],
        ]]])
            ->and(GenerationPayload::input(WireApi::Native, ['input' => [['type' => 'image', 'data' => $base64, 'mime_type' => 'image/jpeg']]]))
            ->toBe(['input' => [['type' => 'image', 'data' => '[image/jpeg, 15 bytes]', 'mime_type' => 'image/jpeg']]])
            ->and(GenerationPayload::input(WireApi::Native, ['messages' => [['role' => 'user', 'content' => 'Hi', 'images' => [$base64]]]]))
            ->toBe(['messages' => [['role' => 'user', 'content' => 'Hi', 'images' => ['[file, 15 bytes]']]]])
            ->and(GenerationPayload::input(WireApi::Native, ['data' => 'plain text']))->toBe(['data' => 'plain text']);
    });
});

describe('model parameters', function (): void {
    it('shows Python\'s defaults for an OpenAI call', function (): void {
        expect(GenerationPayload::modelParameters(WireApi::ChatCompletions, ['model' => 'm', 'messages' => []]))->toBe([
            'temperature' => 1,
            'max_tokens' => 'Infinity',
            'top_p' => 1,
            'frequency_penalty' => 0,
            'presence_penalty' => 0,
        ]);
    });

    it('records the Chat Completions extras as Python does', function (): void {
        expect(GenerationPayload::modelParameters(WireApi::ChatCompletions, [
            'temperature' => 0.3, 'max_tokens' => 50, 'max_completion_tokens' => 80, 'n' => 2, 'seed' => 7,
            'service_tier' => 'priority', 'reasoning_effort' => 'high', 'verbosity' => 'low', 'tool_choice' => 'auto', 'stream' => true,
        ]))->toBe([
            'temperature' => 0.3,
            'top_p' => 1,
            'frequency_penalty' => 0,
            'presence_penalty' => 0,
            'max_completion_tokens' => 80,
            'n' => 2,
            'seed' => 7,
            'service_tier' => 'priority',
            'reasoning_effort' => 'high',
            'verbosity' => 'low',
        ]);
    });

    it('flattens the Responses API reasoning and text options, and keeps max_output_tokens', function (): void {
        expect(GenerationPayload::modelParameters(WireApi::Responses, [
            'max_output_tokens' => 200, 'reasoning' => ['effort' => 'low', 'summary' => 'auto'], 'text' => ['verbosity' => 'low', 'format' => []],
            'include' => ['reasoning.encrypted_content'], 'store' => false,
        ]))->toBe([
            'temperature' => 1,
            'top_p' => 1,
            'frequency_penalty' => 0,
            'presence_penalty' => 0,
            'reasoning_effort' => 'low',
            'reasoning_summary' => 'auto',
            'verbosity' => 'low',
            'max_output_tokens' => 200,
        ]);
    });

    it('records only the parameters LangChain would for a native API', function (): void {
        expect(GenerationPayload::modelParameters(WireApi::Native, ['model' => 'm', 'max_tokens' => 64000, 'temperature' => 0.5, 'thinking' => ['type' => 'enabled']]))
            ->toBe(['temperature' => 0.5, 'max_tokens' => 64000])
            ->and(GenerationPayload::modelParameters(WireApi::Native, ['generation_config' => ['temperature' => 0.4, 'top_p' => 0.9, 'max_output_tokens' => 10]]))
            ->toBe(['temperature' => 0.4, 'top_p' => 0.9]);
    });

    it('takes the tier that served the call from the response', function (): void {
        $parameters = ['temperature' => 1, 'service_tier' => 'auto'];

        expect(GenerationPayload::withServiceTier(WireApi::Responses, $parameters, stepResponse(raw: ['service_tier' => 'default'])))
            ->toBe(['temperature' => 1, 'service_tier' => 'default'])
            ->and(GenerationPayload::withServiceTier(WireApi::Responses, $parameters, stepResponse()))->toBeNull()
            ->and(GenerationPayload::withServiceTier(WireApi::Native, $parameters, stepResponse(raw: ['service_tier' => 'default'])))->toBeNull();
    });
});

describe('output', function (): void {
    it('records the Responses output items, streamed or not, without the encrypted reasoning', function (): void {
        $items = [
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'opaque'],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]],
        ];
        $recorded = [
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK']]],
        ];

        expect(GenerationPayload::output(WireApi::Responses, stepResponse('OK', replayBlocks: $items)))->toBe($recorded)
            ->and(GenerationPayload::output(WireApi::Responses, stepResponse('OK', raw: ['object' => 'response', 'output' => $items])))->toBe($recorded)
            ->and(GenerationPayload::output(WireApi::Responses, stepResponse('OK', replayBlocks: [$items[1]])))->toBe($items[1]);
    });

    it('ports _extract_chat_response for a non-streamed Chat Completions call', function (): void {
        $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{}']];

        expect(GenerationPayload::output(WireApi::ChatCompletions, stepResponse(raw: ['choices' => [
            ['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call], 'reasoning_content' => 'dropped']],
        ]])))->toBe(['role' => 'assistant', 'tool_calls' => [$call], 'content' => null])
            ->and(GenerationPayload::output(WireApi::ChatCompletions, stepResponse(raw: ['choices' => [
                ['message' => ['role' => 'assistant', 'content' => 'A']],
                ['message' => ['role' => 'assistant', 'content' => 'B']],
            ]])))->toBe([['role' => 'assistant', 'content' => 'A'], ['role' => 'assistant', 'content' => 'B']]);
    });

    it('assembles a streamed OpenAI call as Python does, with tool calls in OpenAI\'s shape', function (): void {
        $call = new ToolCall('call_1', 'LookupOrder', ['order' => 'A-1001']);

        expect(GenerationPayload::output(WireApi::ChatCompletions, stepResponse('OK')))->toBe('OK')
            ->and(GenerationPayload::output(WireApi::ChatCompletions, stepResponse('', usage: new TextUsage(29, 116, reasoningTokens: 64), reasoning: 'Thought.')))->toBeNull()
            ->and(GenerationPayload::output(WireApi::ChatCompletions, stepResponse('', [$call, new ToolCall('call_2', 'Ping', [])])))->toBe([
                'role' => 'assistant',
                'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'LookupOrder', 'arguments' => '{"order":"A-1001"}']],
                    ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'Ping', 'arguments' => '{}']],
                ],
            ]);
    });

    it('keeps the reasoning and uses LangChain\'s tool calls for a native API', function (): void {
        expect(GenerationPayload::output(WireApi::Native, stepResponse('OK')))->toBe('OK')
            ->and(GenerationPayload::output(WireApi::Native, stepResponse('OK', usage: new TextUsage(29, 116, reasoningTokens: 64), reasoning: 'One word.')))
            ->toBe(['role' => 'assistant', 'reasoning' => 'One word.', 'content' => 'OK'])
            ->and(GenerationPayload::output(WireApi::Native, stepResponse('', usage: new TextUsage(28, 192, reasoningTokens: 192))))
            ->toBe(['role' => 'assistant', 'reasoning' => '', 'content' => ''])
            ->and(GenerationPayload::output(WireApi::Native, stepResponse('', [new ToolCall('toolu_1', 'LookupOrder', ['order' => 'A-1001'])])))
            ->toBe(['role' => 'assistant', 'content' => '', 'tool_calls' => [['name' => 'LookupOrder', 'args' => ['order' => 'A-1001'], 'id' => 'toolu_1', 'type' => 'tool_call']]]);
    });
});

describe('metadata', function (): void {
    it('adds only what Python\'s integration adds', function (): void {
        $format = ['type' => 'json_schema', 'json_schema' => ['name' => 'answer']];

        expect(GenerationPayload::requestMetadata(WireApi::ChatCompletions, ['response_format' => $format]))->toBe(['response_format' => $format])
            ->and(GenerationPayload::requestMetadata(WireApi::Responses, ['text' => ['format' => $format]]))->toBeNull()
            ->and(GenerationPayload::responseMetadata(WireApi::ChatCompletions, stepResponse('OK', finishReason: FinishReason::Length), streamed: true))->toBe(['finish_reason' => 'length'])
            ->and(GenerationPayload::responseMetadata(WireApi::ChatCompletions, stepResponse('OK'), streamed: false))->toBeNull()
            ->and(GenerationPayload::responseMetadata(WireApi::Responses, stepResponse('OK'), streamed: true))->toBeNull();
    });
});

describe('cost', function (): void {
    it('takes a cost the provider reports as a float, as Python does', function (): void {
        expect(GenerationPayload::reportedCost(WireApi::ChatCompletions, stepResponse(raw: ['usage' => ['cost' => 0.0012]])))->toBe(['total' => 0.0012])
            ->and(GenerationPayload::reportedCost(WireApi::ChatCompletions, stepResponse(raw: ['usage' => ['cost' => 0]])))->toBeNull()
            ->and(GenerationPayload::reportedCost(WireApi::ChatCompletions, stepResponse(raw: ['usage' => 'n/a'])))->toBeNull()
            ->and(GenerationPayload::reportedCost(WireApi::ChatCompletions, stepResponse()))->toBeNull();
    });

    it('records a failure at no cost, in the shape of the matching Python integration', function (): void {
        expect(GenerationPayload::failureCost(WireApi::Responses))->toBe(['input' => 0.0, 'output' => 0.0, 'total' => 0.0])
            ->and(GenerationPayload::failureCost(WireApi::Native))->toBe(['total' => 0.0]);
    });
});
