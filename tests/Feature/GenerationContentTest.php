<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature\GenerationContent;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Base64Image;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Otel\LangfuseAttributes as A;
use Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent;
use Lightit\Langfuse\Tests\Support\Agents\SupportAgent;
use Lightit\Langfuse\Tests\Support\Agents\TieredAgent;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Tracer;

/**
 * Agents run against laravel/ai's real gateways here, with the provider faked at the HTTP layer,
 * so each generation is built from the request laravel/ai actually sends.
 *
 * @return list<array<string, mixed>>
 */
function generations(): array
{
    app(Tracer::class)->flush();

    return array_values(array_filter(
        test()->exporter->spans(),
        static fn (array $span): bool => $span['attributes'][A::OBSERVATION_TYPE] === 'generation',
    ));
}

/**
 * @param array<string, mixed> $span
 */
function attribute(array $span, string $key): mixed
{
    return json_decode($span['attributes'][$key], true);
}

/**
 * @param list<array<string, mixed>> $output
 *
 * @return array<string, mixed>
 */
function openAiResponse(string $id, array $output, int $input, int $outputTokens, string $tier = 'default'): array
{
    return [
        'id' => $id,
        'object' => 'response',
        'model' => 'gpt-5-2025-08-07',
        'status' => 'completed',
        'service_tier' => $tier,
        'output' => $output,
        'usage' => [
            'input_tokens' => $input,
            'input_tokens_details' => ['cached_tokens' => 0],
            'output_tokens' => $outputTokens,
            'output_tokens_details' => ['reasoning_tokens' => 0],
            'total_tokens' => $input + $outputTokens,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function lookupCall(): array
{
    return ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'LookupOrder', 'arguments' => '{"order":"A-1001"}', 'status' => 'completed'];
}

/**
 * @return array<string, mixed>
 */
function answer(string $text): array
{
    return ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
}

/**
 * @param list<array<string, mixed>> $events
 */
function sse(array $events): string
{
    return implode('', array_map(static fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.capture_content', true);
    Config::set('ai.providers.openai.key', 'sk-synthetic');
    Config::set('ai.providers.openrouter.key', 'sk-synthetic');
    Config::set('ai.providers.anthropic.key', 'sk-synthetic');
    Context::flush();

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
});

describe('OpenAI Responses API', function (): void {
    it('records what each step sent, as the Python SDK does, with only the tool output on a stateful continuation', function (): void {
        Http::fake(['*/responses' => Http::sequence()
            ->push(openAiResponse('resp_1', [lookupCall()], 100, 20))
            ->push(openAiResponse('resp_2', [answer('In transit.')], 150, 5)),
        ]);

        (new SupportAgent())->prompt('Where is order A-1001?', model: 'gpt-5');

        [$first, $second] = generations();
        $tools = attribute($first, A::OBSERVATION_INPUT)['tools'];

        expect($first['name'])->toBe('OpenAI-generation')
            ->and(attribute($first, A::OBSERVATION_INPUT)['input'])->toBe([
                ['role' => 'system', 'content' => 'You are a support agent for an online store.'],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Where is order A-1001?']]],
            ])
            ->and(attribute($first, A::OBSERVATION_INPUT)['tool_choice'])->toBe('auto')
            ->and(array_column($tools, 'name'))->toBe(['LookupOrder', 'SummarizerAgent', 'BrokenTool'])
            ->and($tools[0]['parameters'])->toBe([
                'type' => 'object',
                'properties' => ['order' => ['type' => 'string']],
                'required' => ['order'],
                'additionalProperties' => false,
            ])
            // An empty JSON object stays one, as it was sent.
            ->and($first['attributes'][A::OBSERVATION_INPUT])->toContain('"properties":{}')
            ->and(attribute($first, A::OBSERVATION_OUTPUT))->toBe(lookupCall())
            ->and(attribute($second, A::OBSERVATION_INPUT))->toBe([
                'input' => [['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"order":"A-1001","status":"in transit"}']],
                'tools' => $tools,
                'tool_choice' => 'auto',
            ])
            ->and(attribute($second, A::OBSERVATION_OUTPUT))->toBe(answer('In transit.'))
            ->and(attribute($second, A::OBSERVATION_USAGE_DETAILS))->toBe([
                'input' => 150,
                'input_cached_tokens' => 0,
                'output' => 5,
                'output_reasoning_tokens' => 0,
                'total' => 155,
            ])
            ->and($first['attributes'])->not->toHaveKey(A::OBSERVATION_COMPLETION_START_TIME)
            ->and(array_filter(array_keys($first['attributes']), static fn (string $key): bool => str_starts_with($key, A::OBSERVATION_METADATA_PREFIX)))->toBe([]);
    });

    it('records the model parameters Python shows, with max_output_tokens and the tier that served the call', function (): void {
        Http::fake(['*/responses' => Http::response(openAiResponse('resp_1', [answer('OK')], 10, 2, tier: 'flex'))]);

        (new SupportAgent())->prompt('Hi', model: 'gpt-5');
        (new TieredAgent())->prompt('Hi', model: 'gpt-5');

        [$support, $tiered] = generations();

        expect(attribute($support, A::OBSERVATION_MODEL_PARAMETERS))->toBe([
            'temperature' => 0.2,
            'top_p' => 1,
            'frequency_penalty' => 0,
            'presence_penalty' => 0,
            'max_output_tokens' => 1024,
            'service_tier' => 'flex',
        ])
            ->and(attribute($tiered, A::OBSERVATION_MODEL_PARAMETERS))->toBe([
                'temperature' => 1,
                'max_tokens' => 'Infinity',
                'top_p' => 1,
                'frequency_penalty' => 0,
                'presence_penalty' => 0,
                'service_tier' => 'flex',
                'reasoning_effort' => 'low',
            ]);
    });

    it('records a stream\'s output items like a non-streamed call\'s, and when its first byte came', function (): void {
        $completed = openAiResponse('resp_1', [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'opaque'], answer('In transit.')], 40, 12);

        Http::fake(['*/responses' => Http::response(sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5-2025-08-07']],
            ['type' => 'response.output_text.delta', 'delta' => 'In transit.'],
            ['type' => 'response.output_text.done'],
            ['type' => 'response.completed', 'response' => $completed],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        foreach ((new SummarizerAgent())->stream('Where is it?', model: 'gpt-5') as $event) {
            //
        }

        [$generation] = generations();
        $firstByte = attribute($generation, A::OBSERVATION_COMPLETION_START_TIME);

        expect(attribute($generation, A::OBSERVATION_OUTPUT))->toBe([
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
            answer('In transit.'),
        ])
            ->and(attribute($generation, A::OBSERVATION_INPUT))->toBe([
                ['role' => 'system', 'content' => 'Summarize in one line.'],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Where is it?']]],
            ])
            ->and($firstByte)->toBeString()
            ->and(strtotime($firstByte))->toBeGreaterThan(0);
    });

    it('records a failed call with what it sent, at no cost, as the Python SDK does', function (): void {
        Http::fake(['*/responses' => Http::response(['error' => ['message' => 'Slow down.', 'type' => 'rate_limit_exceeded', 'code' => 'rate_limit_exceeded']], 429)]);

        expect(fn () => (new SummarizerAgent())->prompt('notes', model: 'gpt-5'))->toThrow(RateLimitedException::class);

        [$generation] = generations();

        expect($generation['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR')
            ->and(attribute($generation, A::OBSERVATION_COST_DETAILS))->toEqual(['input' => 0, 'output' => 0, 'total' => 0])
            ->and(attribute($generation, A::OBSERVATION_INPUT)[1]['content'][0]['text'])->toBe('notes')
            ->and($generation['attributes'][A::OBSERVATION_MODEL_NAME])->toBe('gpt-5');
    });

    it('records only parameters and usage when content capture is off', function (): void {
        Config::set('langfuse.capture_content', false);
        Http::fake(['*/responses' => Http::response(openAiResponse('resp_1', [answer('OK')], 10, 2))]);

        (new SummarizerAgent())->prompt('Private notes', model: 'gpt-5');

        [$generation] = generations();

        expect($generation['attributes'])->not->toHaveKey(A::OBSERVATION_INPUT)
            ->and($generation['attributes'])->not->toHaveKey(A::OBSERVATION_OUTPUT)
            ->and(json_encode($generation))->not->toContain('Private notes')
            ->and(attribute($generation, A::OBSERVATION_MODEL_PARAMETERS)['service_tier'])->toBe('default');
    });
});

describe('Chat Completions', function (): void {
    it('records the messages sent and the message returned, with the cost OpenRouter reports', function (): void {
        Http::fake(['*/chat/completions' => Http::response([
            'id' => 'gen-1',
            'object' => 'chat.completion',
            'model' => 'openai/gpt-4o-mini',
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'One line.']]],
            'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 4, 'total_tokens' => 34, 'cost' => 0.00042],
        ])]);

        (new SummarizerAgent())->prompt('notes', provider: 'openrouter', model: 'openai/gpt-4o-mini');

        [$generation] = generations();

        expect($generation['name'])->toBe('OpenRouter-generation')
            ->and(attribute($generation, A::OBSERVATION_INPUT))->toBe([
                ['role' => 'system', 'content' => 'Summarize in one line.'],
                ['role' => 'user', 'content' => 'notes'],
            ])
            ->and(attribute($generation, A::OBSERVATION_OUTPUT))->toBe(['role' => 'assistant', 'content' => 'One line.'])
            ->and(attribute($generation, A::OBSERVATION_COST_DETAILS))->toBe(['total' => 0.00042])
            ->and(attribute($generation, A::OBSERVATION_MODEL_PARAMETERS))->toBe([
                'temperature' => 1,
                'max_tokens' => 'Infinity',
                'top_p' => 1,
                'frequency_penalty' => 0,
                'presence_penalty' => 0,
            ]);
    });
});

describe('native APIs', function (): void {
    it('records Anthropic\'s own request body, with file bytes described', function (): void {
        Http::fake(['*/messages' => Http::response([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-6',
            'content' => [['type' => 'text', 'text' => 'A photo.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 50, 'output_tokens' => 3, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ])]);

        (new SummarizerAgent())->prompt('What is this?', [new Base64Image(base64_encode('synthetic-bytes'), 'image/png')], provider: 'anthropic', model: 'claude-sonnet-4-6');

        [$generation] = generations();
        $input = attribute($generation, A::OBSERVATION_INPUT);

        expect($generation['name'])->toBe('Anthropic-generation')
            ->and($input['model'])->toBe('claude-sonnet-4-6')
            ->and($input['system'])->toBe('Summarize in one line.')
            ->and($input['messages'][0]['content'])->toContain(['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => '[image/png, 15 bytes]']])
            ->and(json_encode($generation))->not->toContain(base64_encode('synthetic-bytes'))
            ->and(attribute($generation, A::OBSERVATION_MODEL_PARAMETERS))->toBe(['max_tokens' => 64000])
            ->and($generation['attributes'][A::OBSERVATION_OUTPUT])->toBe('A photo.')
            ->and(attribute($generation, A::OBSERVATION_USAGE_DETAILS))->toBe([
                'input' => 50,
                'input_cached_tokens' => 0,
                'input_cache_creation' => 0,
                'output' => 3,
                'output_reasoning_tokens' => 0,
                'total' => 53,
            ]);
    });
});

it('leaves requests that are not a step\'s alone', function (): void {
    Http::fake([
        'example.test/*' => Http::response(['ok' => true]),
        '*/responses' => Http::response(openAiResponse('resp_1', [answer('OK')], 10, 2)),
    ]);

    Http::post('https://example.test/audit', ['model' => 'gpt-5', 'note' => 'unrelated']);
    (new SummarizerAgent())->prompt('notes', model: 'gpt-5');
    Http::post('https://example.test/audit', ['model' => 'gpt-5', 'note' => 'unrelated']);

    [$generation] = generations();

    expect($generation['attributes'][A::OBSERVATION_INPUT])->not->toContain('unrelated')
        ->and(attribute($generation, A::OBSERVATION_INPUT)[1]['content'][0]['text'])->toBe('notes');
});
