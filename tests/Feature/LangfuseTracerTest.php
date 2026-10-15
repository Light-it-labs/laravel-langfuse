<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\StructuredAnonymousAgent;
use Lightit\Langfuse\Jobs\ExportTracesJob;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\LangfusePrompts;
use Lightit\Langfuse\LangfuseTracer;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Response;

function tracer(): LangfuseTracer
{
    return app(LangfuseTracer::class);
}

function instructedAgent(): AnonymousAgent
{
    return new AnonymousAgent('The system instructions.', [], []);
}

function managedAgent(): AnonymousAgent
{
    return new class('The compiled instructions.', [], []) extends AnonymousAgent {
        public function instructions(): string
        {
            return app(LangfusePrompts::class)->resolve('example-instructions', $this->instructions);
        }
    };
}

/**
 * @return array<int, array<string, mixed>>
 */
function exportedSpans(): array
{
    $dispatched = null;

    Bus::assertDispatched(ExportTracesJob::class, static function (ExportTracesJob $job) use (&$dispatched): bool {
        $dispatched = $job;

        return true;
    });

    /** @var ExportTracesJob $dispatched */
    return $dispatched->payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
}

/**
 * @param array<int, array<string, mixed>> $span
 *
 * @return array<string, mixed>
 */
function attributesOf(array $span): array
{
    $flat = [];

    foreach ($span['attributes'] as $attribute) {
        $flat[$attribute['key']] = reset($attribute['value']);
    }

    return $flat;
}

beforeEach(function (): void {
    Bus::fake();
    Context::flush();
    Config::set('langfuse.enabled', true);
    Config::set('langfuse.capture_content', true);
});

describe('when tracing is disabled', function (): void {
    it('is inert when disabled, so the existing suite does no network work', function (): void {
        Config::set('langfuse.enabled', false);

        expect(tracer()->isEnabled())->toBeFalse();

        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', instructedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 10, completionTokens: 5)
        );
        tracer()->flush();

        Bus::assertNothingDispatched();
    });

    it('ships disabled, so enabling it is always a deliberate act', function (): void {
        expect(packageConfig()['enabled'])->toBeFalse();
    });

    it('ships without content capture, so prompts and completions stay out of Langfuse by default', function (): void {
        expect(packageConfig()['capture_content'])->toBeFalse();
    });
});

describe('trace assembly', function (): void {
    it('emits a root span and a generation span sharing one trace id', function (): void {
        tracer()->startTrace(
            'evaluation',
            'the prompt',
            userId: '42',
            sessionId: 'session-7',
            tags: ['evaluation']
        );
        tracer()->openGeneration('inv-1', instructedAgent(), 'the transcript', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'the draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 120, completionTokens: 45)
        );
        tracer()->endTrace('{"draft":true}');
        tracer()->flush();

        $spans = exportedSpans();

        expect($spans)->toHaveCount(2);

        $generation = $spans[0];
        $root = $spans[1];

        expect($root)->not->toHaveKey('parentSpanId')
            ->and($generation['parentSpanId'])->toBe($root['spanId'])
            ->and($generation['traceId'])->toBe($root['traceId'])
            ->and($root['name'])->toBe('evaluation')
            ->and($generation['name'])->toBe('evaluation')
            ->and($root['status']['code'])->toBe(1);

        expect(attributesOf($root))
            ->toHaveKey('user.id', '42')
            ->toHaveKey('session.id', 'session-7')
            ->toHaveKey('langfuse.observation.type', 'span')
            ->toHaveKey('langfuse.observation.input', 'the prompt')
            ->toHaveKey('langfuse.observation.output', '{"draft":true}');
    });

    it('repeats the trace attributes on every generation, as Langfuse filters observations by them', function (): void {
        Config::set('app.env', 'staging');

        tracer()->startTrace('evaluation', 'the prompt', userId: '42', sessionId: 'session-7', tags: ['evaluation']);
        tracer()->openGeneration('inv-1', instructedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        $generation = exportedSpans()[0];

        expect(attributesOf($generation))
            ->toHaveKey('user.id', '42')
            ->toHaveKey('session.id', 'session-7')
            ->toHaveKey('langfuse.environment', 'staging')
            ->toHaveKey('langfuse.trace.tags')
            ->and($generation['attributes'])->toContain([
                'key' => 'langfuse.trace.tags',
                'value' => ['arrayValue' => ['values' => [['stringValue' => 'evaluation']]]],
            ]);
    });

    it('sends the system instructions and the user prompt as the generation input', function (): void {
        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', instructedAgent(), 'the transcript', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        $input = attributesOf(exportedSpans()[0])['langfuse.observation.input'];

        expect(json_decode((string) $input, true))->toBe([
            ['role' => 'system', 'content' => 'The system instructions.'],
            ['role' => 'user', 'content' => 'the transcript'],
        ]);
    });

    it('attaches the structured output schema as generation metadata', function (): void {
        $agent = new StructuredAnonymousAgent(
            'The system instructions.',
            [],
            [],
            static fn (JsonSchema $schema): array => ['summary' => $schema->string()->required()],
        );

        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', $agent, 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        $schema = json_decode(
            (string) attributesOf(exportedSpans()[0])['langfuse.observation.metadata.output_schema'],
            true,
        );

        expect($schema)->toMatchArray(['type' => 'object', 'required' => ['summary']])
            ->and($schema['properties'])->toHaveKey('summary');
    });

    it('marks the root span as failed when the action fails', function (): void {
        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->failTrace('The draft could not be generated.');
        tracer()->flush();

        $root = exportedSpans()[0];

        expect($root['status'])->toBe(['code' => 2, 'message' => 'The draft could not be generated.'])
            ->and(attributesOf($root))
            ->toHaveKey('langfuse.observation.level', 'ERROR')
            ->not->toHaveKey('langfuse.observation.output');
    });

    it('hangs both attempts of a fallback off the same trace, which their invocation ids do not do', function (): void {
        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('primary', instructedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->failGeneration('primary', 'The model is overloaded.');
        tracer()->openGeneration('fallback', instructedAgent(), 'prompt', 'gemini-flash-lite-latest', 'gemini');
        tracer()->closeGeneration(
            'fallback',
            'the draft',
            'gemini-flash-lite-latest',
            new Usage(promptTokens: 120, completionTokens: 45)
        );
        tracer()->flush();

        $spans = exportedSpans();

        expect($spans)->toHaveCount(3)
            ->and(array_unique(array_column($spans, 'traceId')))->toHaveCount(1)
            ->and(array_unique(array_column($spans, 'spanId')))->toHaveCount(3);

        expect($spans[0]['status']['code'])->toBe(2)
            ->and(attributesOf($spans[0]))->toHaveKey('langfuse.observation.level', 'ERROR')
            ->and($spans[1]['status']['code'])->toBe(1);
    });

    it('serializes usage as a json string rather than a kvlist Langfuse would mangle', function (): void {
        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', instructedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration('inv-1', 'draft', 'gemini-flash-latest', new Usage(
            promptTokens: 120,
            completionTokens: 45,
            cacheReadInputTokens: 30,
            reasoningTokens: 200,
        ));
        tracer()->flush();

        $usage = attributesOf(exportedSpans()[0])['langfuse.observation.usage_details'];

        expect($usage)->toBeString()
            ->and(json_decode((string) $usage, true))
            ->toBe([
                'input' => 120,
                'input_cache_read' => 30,
                'output' => 45,
                'output_reasoning' => 200,
                'total' => 395,
            ]);
    });

    it('records the provider wall time, the only place laravel/ai exposes latency', function (): void {
        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', instructedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->recordProviderTime('inv-1', 1234.5);
        tracer()->closeGeneration(
            'inv-1',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        expect(attributesOf(exportedSpans()[0]))->toHaveKey('gen_ai.provider.duration_ms', 1234.5);
    });

    it('drops prompt and completion text when content capture is off', function (): void {
        Config::set('langfuse.capture_content', false);

        $agent = new StructuredAnonymousAgent(
            'The system instructions.',
            [],
            [],
            static fn (JsonSchema $schema): array => ['summary' => $schema->string()->required()],
        );

        tracer()->startTrace('evaluation', 'the root prompt');
        tracer()->openGeneration('inv-1', $agent, 'the transcript', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'the draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 120, completionTokens: 45)
        );
        tracer()->endTrace('the final draft');
        tracer()->flush();

        [$generation, $root] = exportedSpans();

        expect(attributesOf($generation))
            ->not->toHaveKey('langfuse.observation.input')
            ->not->toHaveKey('langfuse.observation.output')
            ->not->toHaveKey('langfuse.observation.metadata.output_schema')
            ->toHaveKey('langfuse.observation.usage_details');

        expect(attributesOf($root))
            ->not->toHaveKey('langfuse.observation.input')
            ->not->toHaveKey('langfuse.observation.output');

        expect((string) json_encode(exportedSpans()))
            ->not->toContain('the transcript')
            ->not->toContain('The system instructions.')
            ->not->toContain('the root prompt')
            ->not->toContain('the final draft');
    });

    it('never lets a tracing fault escape into the user request', function (): void {
        tracer()->closeGeneration(
            'never-opened',
            'draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        Bus::assertNothingDispatched();
    });
});

describe('the export request', function (): void {
    it('posts the payload to the otel traces endpoint with the ingestion version header', function (): void {
        $mock = MockClient::global(['*' => MockResponse::make([], 200)]);

        (new ExportTracesJob(['resourceSpans' => []]))->handle(app(LangfuseConnector::class));

        $mock->assertSent(function (mixed $request, Response $response): bool {
            $pending = $response->getPendingRequest();

            expect($pending->getUrl())->toContain('/api/public/otel/v1/traces')
                ->and($pending->headers()->get('x-langfuse-ingestion-version'))->toBe('4')
                ->and($pending->headers()->get('Authorization'))->toStartWith('Basic ');

            return true;
        });

        MockClient::destroyGlobal();
    });

    it('is addressed at the configured host', function (): void {
        expect((new ExportTracesRequest([]))->resolveEndpoint())->toBe('/api/public/otel/v1/traces');
    });
});

describe('prompt version linking', function (): void {
    beforeEach(function (): void {
        Cache::flush();
    });

    afterEach(function (): void {
        MockClient::destroyGlobal();
    });

    it('links the first attempt to the prompt version its own instructions resolved', function (): void {
        Config::set('langfuse.prompts.enabled', true);
        MockClient::global([
            GetPromptRequest::class => MockResponse::make(['prompt' => 'Instructions from Langfuse.', 'version' => 7]),
        ]);

        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', managedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'the draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        $attributes = attributesOf(exportedSpans()[0]);

        expect($attributes)
            ->toHaveKey('langfuse.observation.prompt.name', 'example-instructions')
            ->toHaveKey('langfuse.observation.prompt.version', '7')
            ->and(json_decode((string) $attributes['langfuse.observation.input'], true)[0]['content'])
            ->toBe('Instructions from Langfuse.');
    });

    it('drops a stale prompt version when this attempt fell back to the compiled instructions', function (): void {
        Config::set('langfuse.prompts.enabled', false);
        Context::add(LangfusePrompts::CONTEXT_PROMPT_NAME, 'example-instructions');
        Context::add(LangfusePrompts::CONTEXT_PROMPT_VERSION, 7);

        tracer()->startTrace('evaluation', 'the prompt');
        tracer()->openGeneration('inv-1', managedAgent(), 'prompt', 'gemini-flash-latest', 'gemini');
        tracer()->closeGeneration(
            'inv-1',
            'the draft',
            'gemini-flash-latest',
            new Usage(promptTokens: 1, completionTokens: 1)
        );
        tracer()->flush();

        expect(attributesOf(exportedSpans()[0]))
            ->not->toHaveKey('langfuse.observation.prompt.name')
            ->not->toHaveKey('langfuse.observation.prompt.version');
    });
});
