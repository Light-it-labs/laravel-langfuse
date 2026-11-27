<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature\AgentTracing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Exceptions\ToolExecutionException;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Listeners\AgentRun;
use Lightit\Langfuse\Otel\LangfuseAttributes as A;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Lightit\Langfuse\Tests\Support\Agents\ChatAgent;
use Lightit\Langfuse\Tests\Support\Agents\ConversationalSupportAgent;
use Lightit\Langfuse\Tests\Support\Agents\ManagedAgent;
use Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent;
use Lightit\Langfuse\Tests\Support\Agents\SupportAgent;
use Lightit\Langfuse\Tests\Support\InMemoryConversationStore;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

/**
 * @return list<array<string, mixed>>
 */
function flushed(): array
{
    app(Tracer::class)->flush();

    return test()->exporter->spans();
}

/**
 * @param list<array<string, mixed>> $spans
 *
 * @return list<array<string, mixed>>
 */
function ofType(array $spans, string $type): array
{
    return array_values(array_filter($spans, static fn (array $span): bool => $span['attributes'][A::OBSERVATION_TYPE] === $type));
}

/**
 * @param list<array<string, mixed>> $spans
 *
 * @return array<string, mixed>
 */
function named(array $spans, string $name): array
{
    foreach ($spans as $span) {
        if ($span['name'] === $name) {
            return $span;
        }
    }

    throw new \RuntimeException("No span named {$name} was exported.");
}

/**
 * @param list<array<string, mixed>> $spans
 * @param array<string, mixed> $parent
 *
 * @return list<array<string, mixed>>
 */
function childrenOf(array $spans, array $parent): array
{
    return array_values(array_filter($spans, static fn (array $span): bool => ($span['parentSpanId'] ?? null) === $parent['spanId']));
}

/**
 * @param list<array<string, mixed>> $spans
 */
function expectEverySession(array $spans, string $sessionId): void
{
    expect($spans)->not->toBeEmpty()
        ->and($sessionId)->not->toBe('');

    foreach ($spans as $span) {
        expect($span['attributes'][A::SESSION_ID] ?? null)->toBe($sessionId, "{$span['name']} carries no session id.");
    }
}

/**
 * @param array<string, mixed> $span
 *
 * @return array<string, mixed>
 */
function metadataOf(array $span): array
{
    $metadata = [];

    foreach ($span['attributes'] as $key => $value) {
        if (str_starts_with($key, A::OBSERVATION_METADATA_PREFIX)) {
            $metadata[substr($key, strlen(A::OBSERVATION_METADATA_PREFIX))] = json_decode($value, true);
        }
    }

    return $metadata;
}

/**
 * @param array<string, mixed> $span
 */
function jsonAttribute(array $span, string $key): mixed
{
    return json_decode($span['attributes'][$key], true);
}

function lookupThenAnswer(): array
{
    return [
        new ToolCall('call-1', 'LookupOrder', ['order' => 'A-1001']),
        new TextResponse('Order A-1001 is in transit.', new TextUsage(1012, 64, cacheReadInputTokens: 200), new Meta('openai', 'gpt-5-2025-08-07')),
    ];
}

/**
 * @return array<string, int>
 */
function usageOfTheAnswer(): array
{
    return ['input' => 812, 'input_cached_tokens' => 200, 'output' => 64, 'output_reasoning_tokens' => 0, 'total' => 1076];
}

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.capture_content', true);
    Config::set('langfuse.environment', 'testing');
    Context::flush();

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
});

describe('prompt()', function (): void {
    it('traces a run as an agent with one generation, in a trace of its own', function (): void {
        SummarizerAgent::fake([new TextResponse('One line.', new TextUsage(96, 22), new Meta('openai', 'gpt-5-mini'))]);

        $response = (new SummarizerAgent())->prompt('Left depot 08:10. Gate code required.');

        $spans = flushed();
        [$agent] = ofType($spans, 'agent');
        [$generation] = ofType($spans, 'generation');

        expect($spans)->toHaveCount(2)
            ->and($agent['name'])->toBe('SummarizerAgent')
            ->and($agent)->not->toHaveKey('parentSpanId')
            ->and($agent['attributes'][A::OBSERVATION_INPUT])->toBe('Left depot 08:10. Gate code required.')
            ->and($agent['attributes'][A::OBSERVATION_OUTPUT])->toBe('One line.')
            ->and(metadataOf($agent))->toMatchArray([
                'agent' => SummarizerAgent::class,
                'invocation_id' => $response->invocationId,
            ])
            ->and($generation['name'])->toBe('OpenAI-generation')
            ->and($generation['parentSpanId'])->toBe($agent['spanId'])
            ->and($generation['traceId'])->toBe($agent['traceId'])
            ->and($generation['attributes'][A::OBSERVATION_MODEL_NAME])->toBe('gpt-5-mini')
            ->and($generation['attributes'][A::OBSERVATION_OUTPUT])->toBe('One line.')
            ->and(jsonAttribute($generation, A::OBSERVATION_INPUT))->toBe([
                ['role' => 'system', 'content' => 'Summarize in one line.'],
                ['role' => 'user', 'content' => 'Left depot 08:10. Gate code required.'],
            ])
            ->and(jsonAttribute($generation, A::OBSERVATION_USAGE_DETAILS))->toBe([
                'input' => 96,
                'input_cached_tokens' => 0,
                'output' => 22,
                'output_reasoning_tokens' => 0,
                'total' => 118,
            ])
            ->and(metadataOf($generation))->toBe([]);
    });

    it('opens a separate trace for each independent call', function (): void {
        SummarizerAgent::fake(['first', 'second']);

        (new SummarizerAgent())->prompt('one');
        (new SummarizerAgent())->prompt('two');

        $agents = ofType(flushed(), 'agent');

        expect($agents)->toHaveCount(2)
            ->and($agents[0]['traceId'])->not->toBe($agents[1]['traceId']);
    });

    it('nests under an open observation instead of opening a trace', function (): void {
        SummarizerAgent::fake(['done']);
        $tracer = app(Tracer::class);
        $wrapper = $tracer->startObservation('reply-to-ticket');

        $tracer->withActive($wrapper, fn () => (new SummarizerAgent())->prompt('notes'));
        $wrapper->end();

        [$agent] = ofType(flushed(), 'agent');

        expect($agent['parentSpanId'])->toBe($wrapper->id)
            ->and($agent['traceId'])->toBe($wrapper->traceId)
            ->and($tracer->current())->toBeNull();
    });

    it('describes tools and attachments without their contents', function (): void {
        SupportAgent::fake(['ok']);

        (new SupportAgent())->prompt('Check this', [new Base64Image(base64_encode('synthetic-bytes'), 'image/png')]);

        [$agent] = ofType(flushed(), 'agent');
        $metadata = metadataOf($agent);

        expect($metadata['tools'])->toBe([
            ['name' => 'LookupOrder', 'description' => 'Looks up an order by its number.'],
            ['name' => 'SummarizerAgent', 'description' => 'Delegates a task to the SummarizerAgent sub-agent and returns its response. Pass a clear, self-contained task description as the sub-agent runs in isolation and has no access to the parent conversation history.'],
            ['name' => 'BrokenTool', 'description' => 'Always fails.'],
        ])
            ->and($metadata['attachments'])->toBe([
                ['type' => 'base64-image', 'name' => null, 'mime' => 'image/png', 'size' => 15],
            ])
            ->and(json_encode($agent['attributes']))->not->toContain(base64_encode('synthetic-bytes'));
    });
});

describe('the tool loop', function (): void {
    it('records a generation per step and each tool as a sibling under the agent', function (): void {
        SupportAgent::fake(lookupThenAnswer());

        (new SupportAgent())->prompt('Where is order A-1001?');

        $spans = flushed();
        [$agent] = ofType($spans, 'agent');
        $generations = ofType($spans, 'generation');
        [$tool] = ofType($spans, 'tool');

        expect($generations)->toHaveCount(2)
            ->and($tool['name'])->toBe('LookupOrder')
            ->and($tool['parentSpanId'])->toBe($agent['spanId'])
            ->and(jsonAttribute($tool, A::OBSERVATION_INPUT))->toBe(['order' => 'A-1001'])
            ->and(jsonAttribute($tool, A::OBSERVATION_OUTPUT))->toBe(['order' => 'A-1001', 'status' => 'in transit'])
            ->and(array_column($generations, 'parentSpanId'))->each->toBe($agent['spanId'])
            ->and(jsonAttribute($generations[0], A::OBSERVATION_OUTPUT))->toBe([
                'role' => 'assistant',
                'tool_calls' => [['id' => 'call-1', 'type' => 'function', 'function' => ['name' => 'LookupOrder', 'arguments' => '{"order":"A-1001"}']]],
            ])
            ->and(jsonAttribute($generations[1], A::OBSERVATION_INPUT))->toBe([
                ['role' => 'system', 'content' => 'You are a support agent for an online store.'],
                ['role' => 'user', 'content' => 'Where is order A-1001?'],
                ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call-1', 'name' => 'LookupOrder', 'arguments' => ['order' => 'A-1001']]]],
                ['role' => 'tool', 'tool_call_id' => 'call-1', 'name' => 'LookupOrder', 'content' => '{"order":"A-1001","status":"in transit"}'],
            ])
            ->and(jsonAttribute($generations[1], A::OBSERVATION_USAGE_DETAILS))->toBe(usageOfTheAnswer())
            ->and($generations[1]['attributes'][A::OBSERVATION_MODEL_NAME])->toBe('gpt-5-2025-08-07')
            ->and(jsonAttribute($generations[0], A::OBSERVATION_MODEL_PARAMETERS))->toBe([
                'temperature' => 0.2,
                'top_p' => 1,
                'frequency_penalty' => 0,
                'presence_penalty' => 0,
                'max_output_tokens' => 1024,
            ]);

        expect($tool['startTimeUnixNano'] >= $generations[0]['endTimeUnixNano'])->toBeTrue()
            ->and($generations[1]['startTimeUnixNano'] >= $tool['endTimeUnixNano'])->toBeTrue();
    });

    it('marks a failed tool as ERROR, and the agent only when the failure ended its run', function (): void {
        SupportAgent::fake([new ToolCall('call-1', 'BrokenTool', []), 'Sorry, the order service is down.']);

        try {
            (new SupportAgent())->prompt('Break it');
            $aborted = false;
        } catch (RuntimeException) {
            $aborted = true;
        }

        $spans = flushed();
        [$tool] = ofType($spans, 'tool');
        [$agent] = ofType($spans, 'agent');

        // laravel/ai 1.4 hands a failed tool back to the model as a failed result; before that, the
        // failure ended the run.
        expect($aborted)->toBe(! class_exists(ToolExecutionException::class))
            ->and($tool['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR')
            ->and($tool['attributes'][A::OBSERVATION_STATUS_MESSAGE])->toBe('The order service is down.')
            ->and(app(Tracer::class)->current())->toBeNull()
            ->and(app(Tracer::class)->openObservations())->toBe([]);

        if ($aborted) {
            expect($agent['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR');
        } else {
            // A level left at DEFAULT is not sent at all.
            expect($agent['attributes'])->not->toHaveKey(A::OBSERVATION_LEVEL)
                ->and(ofType($spans, 'generation'))->toHaveCount(2);
        }
    });

    it('nests a sub-agent under the tool that called it', function (): void {
        SupportAgent::fake([
            new ToolCall('call-1', 'SummarizerAgent', ['task' => 'Summarize the notes']),
            'Here is the summary.',
        ]);
        SummarizerAgent::fake(['In transit.']);

        (new SupportAgent())->prompt('Summarize order A-1001');

        $spans = flushed();
        $agents = ofType($spans, 'agent');
        [$tool] = ofType($spans, 'tool');
        $parent = $agents[array_search('SupportAgent', array_column($agents, 'name'), true)];
        $child = $agents[array_search('SummarizerAgent', array_column($agents, 'name'), true)];
        $childGeneration = array_values(array_filter(
            ofType($spans, 'generation'),
            fn (array $g): bool => $g['parentSpanId'] === $child['spanId'],
        ));

        expect($tool['name'])->toBe('SummarizerAgent')
            ->and($tool['parentSpanId'])->toBe($parent['spanId'])
            ->and($child['parentSpanId'])->toBe($tool['spanId'])
            ->and($child['traceId'])->toBe($parent['traceId'])
            ->and($childGeneration)->toHaveCount(1)
            ->and($tool['attributes'][A::OBSERVATION_OUTPUT])->toBe('In transit.');
    });
});

describe('failover', function (): void {
    it('keeps the failed attempt as an ERROR generation marked failed_over, in the same trace', function (): void {
        SummarizerAgent::fake(function (string $prompt, $attachments, $provider) {
            if ($provider->name() === 'openai') {
                throw RateLimitedException::forProvider('openai');
            }

            return 'Answered by the fallback.';
        });

        $response = (new SummarizerAgent())->prompt('notes', provider: ['openai' => 'gpt-5', 'anthropic' => 'claude-sonnet-4-6']);

        $spans = flushed();
        [$agent] = ofType($spans, 'agent');
        [$failed, $succeeded] = ofType($spans, 'generation');

        expect($response->text)->toBe('Answered by the fallback.')
            ->and(ofType($spans, 'agent'))->toHaveCount(1)
            ->and($agent)->not->toHaveKey('status')
            ->and($failed['parentSpanId'])->toBe($agent['spanId'])
            ->and($failed['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR')
            ->and($failed['attributes'][A::OBSERVATION_STATUS_MESSAGE])->toBe('Application rate limited by AI provider [openai].')
            ->and($failed['attributes'][A::OBSERVATION_MODEL_NAME])->toBe('gpt-5')
            ->and($failed['name'])->toBe('OpenAI-generation')
            ->and(metadataOf($failed))->toBe(['failed_over' => true])
            ->and(jsonAttribute($failed, A::OBSERVATION_COST_DETAILS))->toEqual(['input' => 0, 'output' => 0, 'total' => 0])
            ->and($succeeded['name'])->toBe('Anthropic-generation')
            ->and($succeeded['attributes'])->not->toHaveKey(A::OBSERVATION_LEVEL)
            ->and($succeeded['attributes'])->not->toHaveKey(A::OBSERVATION_COST_DETAILS)
            ->and(metadataOf($succeeded))->toBe([]);
    });

    it('marks the agent as ERROR when every provider fails', function (): void {
        SummarizerAgent::fake(fn () => throw RateLimitedException::forProvider('any'));

        expect(fn () => (new SummarizerAgent())->prompt('notes', provider: ['openai' => 'gpt-5', 'anthropic' => 'claude-sonnet-4-6']))
            ->toThrow(RateLimitedException::class);

        $spans = flushed();
        [$agent] = ofType($spans, 'agent');
        $generations = ofType($spans, 'generation');

        expect($agent['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR')
            ->and($generations)->toHaveCount(2)
            ->and(metadataOf($generations[0]))->toHaveKey('failed_over')
            ->and(metadataOf($generations[1]))->not->toHaveKey('failed_over');
    });
});

describe('streams', function (): void {
    it('traces a stream consumed to the end with the same shape as prompt()', function (): void {
        SupportAgent::fake(lookupThenAnswer());

        $stream = (new SupportAgent())->stream('Where is order A-1001?');

        expect(flushed())->toBe([]);

        foreach ($stream as $event) {
            //
        }

        $spans = flushed();
        [$agent] = ofType($spans, 'agent');

        expect(ofType($spans, 'generation'))->toHaveCount(2)
            ->and(ofType($spans, 'tool'))->toHaveCount(1)
            ->and($agent['attributes'][A::OBSERVATION_OUTPUT])->toBe('Order A-1001 is in transit.')
            ->and(jsonAttribute(ofType($spans, 'generation')[1], A::OBSERVATION_USAGE_DETAILS))->toBe(usageOfTheAnswer())
            ->and(app(Tracer::class)->current())->toBeNull();
    });

    it('leaves an abandoned stream open, without making it current', function (): void {
        SupportAgent::fake(lookupThenAnswer());

        $stream = (new SupportAgent())->stream('Where is order A-1001?');

        foreach ($stream as $event) {
            break;
        }

        $tracer = app(Tracer::class);
        $open = array_map(fn ($o): string => $o->type->value, $tracer->openObservations());

        expect(ofType(flushed(), 'agent'))->toBe([])
            ->and($open)->toBe(['agent', 'generation'])
            ->and($tracer->current())->toBeNull();
    });

    it('nests a stream under the parent a wrapper reserved for it', function (): void {
        SummarizerAgent::fake(['done']);
        $tracer = app(Tracer::class);
        $wrapper = $tracer->startObservation('stream-endpoint');

        $stream = (new SummarizerAgent())->stream('notes');
        $tracer->reserveParent($stream->invocationId, $wrapper);

        foreach ($stream as $event) {
            //
        }

        $wrapper->end();
        [$agent] = ofType(flushed(), 'agent');

        expect($agent['parentSpanId'])->toBe($wrapper->id);
    });
});

describe('approvals and sessions', function (): void {
    beforeEach(function (): void {
        app()->instance(ConversationStore::class, new InMemoryConversationStore());
    });

    it('ends a paused run marked as awaiting approval, with the new conversation as its session', function (): void {
        ChatAgent::fake([
            AgentResponse::fakeWithPendingApprovals([new PendingApproval('call-1', 'RefundOrder', ['order' => 'A-1001'])]),
        ]);

        $response = (new ChatAgent())->prompt('Refund order A-1001');

        $spans = flushed();
        $agent = named($spans, 'ChatAgent');

        // laravel/ai 1.x mints the conversation id itself rather than asking the store for one.
        expect($response->conversationId)->toBeString()->not->toBe('')
            ->and(metadataOf($agent)['awaiting_approval'])->toBe(['RefundOrder'])
            ->and($spans)->each(fn ($span) => $span->attributes->{A::SESSION_ID}->toBe($response->conversationId))
            ->and(app(Tracer::class)->openObservations())->toBe([]);
    });

    it('nests the title agent of a new conversation under its run, with the conversation as its session', function (): void {
        if (! class_exists(ConversationTitleAgent::class)) {
            $this->markTestSkipped('laravel/ai before 1.4 titles a conversation without an agent run.');
        }

        ChatAgent::fake([
            AgentResponse::fakeWithPendingApprovals([new PendingApproval('call-1', 'RefundOrder', ['order' => 'A-1001'])]),
        ]);

        $response = (new ChatAgent())->prompt('Refund order A-1001');

        $spans = flushed();
        $chat = named($spans, 'ChatAgent');
        $title = named($spans, 'ConversationTitleAgent');
        $titleGenerations = childrenOf($spans, $title);

        // The run, its generation, the title agent and the title agent's generation.
        expect($spans)->toHaveCount(4)
            ->and($title['parentSpanId'] ?? null)->toBe($chat['spanId'])
            ->and($titleGenerations)->toHaveCount(1);
        expectEverySession($spans, (string) $response->conversationId);
    });

    it('keeps the real times of a handed-off title agent and its generation, inside the run', function (): void {
        if (! class_exists(ConversationTitleAgent::class)) {
            $this->markTestSkipped('laravel/ai before 1.4 titles a conversation without an agent run.');
        }

        ChatAgent::fake([
            AgentResponse::fakeWithPendingApprovals([new PendingApproval('call-1', 'RefundOrder', ['order' => 'A-1001'])]),
        ]);

        (new ChatAgent())->prompt('Refund order A-1001');

        $spans = flushed();
        $chat = named($spans, 'ChatAgent');
        $title = named($spans, 'ConversationTitleAgent');
        [$titleGeneration] = childrenOf($spans, $title);

        expect($title['startTimeUnixNano'] >= $chat['startTimeUnixNano'])->toBeTrue()
            ->and($titleGeneration['startTimeUnixNano'] >= $title['startTimeUnixNano'])->toBeTrue()
            ->and($titleGeneration['endTimeUnixNano'] <= $title['endTimeUnixNano'])->toBeTrue()
            // Ended when it finished, not when the run that stamped its session ended.
            ->and($title['endTimeUnixNano'] < $chat['endTimeUnixNano'])->toBeTrue()
            ->and($titleGeneration['endTimeUnixNano'] < $chat['endTimeUnixNano'])->toBeTrue();
    });

    it('ends a handed-off title agent without a session when the run fails', function (): void {
        if (! class_exists(ConversationTitleAgent::class)) {
            $this->markTestSkipped('laravel/ai before 1.4 titles a conversation without an agent run.');
        }

        ConversationalSupportAgent::fake([
            new ToolCall('call-1', 'LookupOrder', ['order' => 'A-1001']),
            fn (): never => throw new RuntimeException('The provider went away.'),
        ]);

        expect(fn () => (new ConversationalSupportAgent())->forUser((object) ['id' => 7])->prompt('Where is order A-1001?'))
            ->toThrow(RuntimeException::class, 'The provider went away.');

        $spans = flushed();
        $run = named($spans, 'ConversationalSupportAgent');
        $title = named($spans, 'ConversationTitleAgent');

        expect($run['attributes'][A::OBSERVATION_LEVEL])->toBe('ERROR')
            ->and($title['parentSpanId'] ?? null)->toBe($run['spanId'])
            ->and($title['attributes'])->not->toHaveKey(A::SESSION_ID)
            ->and($title['endTimeUnixNano'] <= $run['endTimeUnixNano'])->toBeTrue()
            ->and(app(Tracer::class)->openObservations())->toBe([]);
    });

    it('stamps a new conversation on its sub-agents, however deep, once the run ends', function (): void {
        ConversationalSupportAgent::fake([
            new ToolCall('call-1', 'SupportAgent', ['task' => 'Summarize order A-1001']),
            'Here is what I found.',
        ]);
        SupportAgent::fake([
            new ToolCall('call-2', 'SummarizerAgent', ['task' => 'Summarize the notes']),
            'Summarized.',
        ]);
        SummarizerAgent::fake(['In transit.']);

        $response = (new ConversationalSupportAgent())->forUser((object) ['id' => 7])->prompt('What happened to order A-1001?');

        $spans = flushed();
        $run = named($spans, 'ConversationalSupportAgent');
        $support = named($spans, 'SupportAgent');
        $summarizer = named($spans, 'SummarizerAgent');
        $toolNamed = fn (string $name): array => array_values(array_filter(ofType($spans, 'tool'), fn (array $t): bool => $t['name'] === $name))[0];

        expect($toolNamed('SupportAgent')['parentSpanId'])->toBe($run['spanId'])
            ->and($support['parentSpanId'])->toBe($toolNamed('SupportAgent')['spanId'])
            ->and($toolNamed('SummarizerAgent')['parentSpanId'])->toBe($support['spanId'])
            ->and($summarizer['parentSpanId'])->toBe($toolNamed('SummarizerAgent')['spanId'])
            ->and($summarizer['endTimeUnixNano'] < $run['endTimeUnixNano'])->toBeTrue();
        expectEverySession($spans, (string) $response->conversationId);
    });

    it('leaves what a run that never ended was holding to the end of the unit of work, at its real times and without a session', function (): void {
        $tracer = app(Tracer::class);
        $outer = $tracer->startObservation('ChatAgent', as: ObservationType::Agent);
        $owner = new AgentRun($outer, streamed: false, awaitsSessionId: true);
        $inner = $tracer->startObservation('ConversationTitleAgent', as: ObservationType::Agent, parent: $outer);
        $nested = new AgentRun($inner, streamed: false, awaitsSessionId: false, sessionOwner: $owner);
        $generation = $tracer->startObservation('title-generation', as: ObservationType::Generation, parent: $inner);

        $nested->finish($generation);
        $nested->end(null);

        expect(flushed())->toBe([])
            ->and($generation->finishedAt)->not->toBeNull()
            ->and($inner->finishedAt)->not->toBeNull();

        // The enclosing run never reaches end(): an abandoned stream, a killed job.
        WorkLifecycle::finish(app());

        $spans = test()->exporter->spans();
        $title = named($spans, 'ConversationTitleAgent');
        $titleGeneration = named($spans, 'title-generation');
        $chat = named($spans, 'ChatAgent');

        expect($spans)->toHaveCount(3)
            ->and($titleGeneration['endTimeUnixNano'])->toBe($generation->finishedAt?->toNanoString())
            ->and($title['endTimeUnixNano'])->toBe($inner->finishedAt?->toNanoString())
            ->and($title['attributes'])->not->toHaveKey(A::OBSERVATION_LEVEL)
            ->and($chat['attributes'][A::OBSERVATION_LEVEL])->toBe('WARNING');

        foreach ($spans as $span) {
            expect($span['attributes'])->not->toHaveKey(A::SESSION_ID);
        }

        expect($tracer->openObservations())->toBe([]);
    });

    it('stamps a continued conversation on every observation from the start', function (): void {
        ChatAgent::fake(['Hello again.']);

        (new ChatAgent())->continue('conversation-7')->prompt('Hi');

        $spans = flushed();

        expect($spans)->toHaveCount(2)
            ->and($spans)->each(fn ($span) => $span->attributes->{A::SESSION_ID}->toBe('conversation-7'));
    });

    it('keeps a propagated session over the conversation id', function (): void {
        ChatAgent::fake(['Hello.']);
        $tracer = app(Tracer::class);

        $tracer->propagate(
            PropagatedAttributes::make(sessionId: 'ticket-42'),
            fn () => (new ChatAgent())->continue('conversation-7')->prompt('Hi'),
        );

        expect(flushed())->each(fn ($span) => $span->attributes->{A::SESSION_ID}->toBe('ticket-42'));
    });
});

describe('content capture', function (): void {
    it('drops every input, output and message when capture is off, and keeps the rest', function (): void {
        Config::set('langfuse.capture_content', false);
        SupportAgent::fake(lookupThenAnswer());

        (new SupportAgent())->prompt('Where is order A-1001?');

        $spans = flushed();
        $generations = ofType($spans, 'generation');

        expect($spans)->toHaveCount(4)
            ->and($spans)->each(fn ($span) => $span->attributes->not->toHaveKey(A::OBSERVATION_INPUT)->not->toHaveKey(A::OBSERVATION_OUTPUT))
            ->and($generations[1]['attributes'][A::OBSERVATION_MODEL_NAME])->toBe('gpt-5-2025-08-07')
            ->and(jsonAttribute($generations[1], A::OBSERVATION_USAGE_DETAILS))->toBe(usageOfTheAnswer())
            ->and(metadataOf(ofType($spans, 'agent')[0])['tools'])->toHaveCount(3);
    });

    it('records nothing while tracing is off', function (): void {
        Config::set('langfuse.public_key', '');
        SupportAgent::fake(lookupThenAnswer());

        (new SupportAgent())->prompt('Where is order A-1001?');

        expect(flushed())->toBe([])
            ->and(app(Tracer::class)->current())->toBeNull();
    });
});

describe('prompt linking', function (): void {
    afterEach(function (): void {
        MockClient::destroyGlobal();
    });

    it('links each generation to the Langfuse prompt the instructions came from', function (): void {
        Cache::flush();
        MockClient::global([
            GetPromptRequest::class => MockResponse::make(['name' => 'support-instructions', 'prompt' => 'Managed instructions.', 'version' => 7]),
        ]);
        ManagedAgent::fake(['ok']);

        (new ManagedAgent())->prompt('Hi');

        [$generation] = ofType(flushed(), 'generation');

        expect($generation['attributes'][A::OBSERVATION_PROMPT_NAME])->toBe('support-instructions')
            ->and($generation['attributes'][A::OBSERVATION_PROMPT_VERSION])->toBe(7)
            ->and(jsonAttribute($generation, A::OBSERVATION_INPUT)[0])->toBe(['role' => 'system', 'content' => 'Managed instructions.']);
    });

    it('links nothing when the instructions are compiled in', function (): void {
        Context::addHidden('langfuse.prompt_name', 'left-over-from-another-agent');
        Context::addHidden('langfuse.prompt_version', 3);
        SummarizerAgent::fake(['ok']);

        (new SummarizerAgent())->prompt('Hi');

        [$generation] = ofType(flushed(), 'generation');

        expect($generation['attributes'])->not->toHaveKey(A::OBSERVATION_PROMPT_NAME)
            ->and($generation['attributes'])->not->toHaveKey(A::OBSERVATION_PROMPT_VERSION);
    });
});

it('never lets a tracing failure reach the agent', function (): void {
    SupportAgent::fake(['ok']);
    app()->instance(Exporter::class, new class implements Exporter {
        public function export(array $spans): void
        {
            throw new RuntimeException('Langfuse is down.');
        }
    });

    $response = (new SupportAgent())->prompt('Hi');
    app(Tracer::class)->flush();

    expect($response->text)->toBe('ok');
});
