<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Log\Context\Events\ContextHydrated;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Tests\Support\Agents\LookupOrder;
use Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent;
use Lightit\Langfuse\Tests\Support\Agents\SupportAgent;
use Lightit\Langfuse\Tracing\QueuedTraceContext;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

/**
 * Tracing must never fail or change the work it describes. Every collaborator it leans on is broken
 * at once, and each flow must return exactly what it returns with tracing switched off.
 */
final class ExplodingExporter implements Exporter
{
    public static int $calls = 0;

    public function export(array $spans): void
    {
        self::$calls++;

        throw new RuntimeException('The exporter blew up.');
    }
}

final class ToolWithBrokenDefinition implements Tool
{
    public function description(): string
    {
        throw new RuntimeException('The description blew up.');
    }

    public function handle(Request $request): string
    {
        return 'handled';
    }

    public function schema(JsonSchema $schema): array
    {
        throw new RuntimeException('The schema blew up.');
    }
}

final class AgentWithBrokenTool implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a support agent.';
    }

    public function tools(): iterable
    {
        return [new LookupOrder(), new ToolWithBrokenDefinition()];
    }
}

/**
 * Runs the flow once with tracing off and once with everything broken, returning both results.
 *
 * @param \Closure(): mixed $flow
 *
 * @return array{0: mixed, 1: mixed}
 */
function untracedAndBroken(\Closure $flow, \Closure $fakes): array
{
    Config::set('langfuse.tracing_enabled', false);
    $fakes();
    $untraced = $flow();

    Config::set('langfuse.tracing_enabled', true);
    Config::set('langfuse.capture_content', true);
    app()->forgetScopedInstances();
    $maskCalls = 0;
    Langfuse::mask(static function (mixed $data) use (&$maskCalls): never {
        $maskCalls++;

        throw new RuntimeException('The mask blew up.');
    });
    ExplodingExporter::$calls = 0;
    $fakes();

    $broken = $flow();
    WorkLifecycle::finish(app());

    // The broken collaborators were really exercised, not skipped by a tracer that gave up early.
    expect($maskCalls)->toBeGreaterThan(0)
        ->and(ExplodingExporter::$calls)->toBeGreaterThan(0);

    return [$untraced, $broken];
}

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    app()->instance(Exporter::class, new ExplodingExporter());
    Cache::shouldReceive('get', 'put', 'flexible', 'remember', 'forget')->andThrow(new RuntimeException('The cache blew up.'));
    Log::spy();
});

it('returns the same answer from a tool loop with a sub-agent', function (): void {
    [$untraced, $broken] = untracedAndBroken(
        fn () => (new SupportAgent())->prompt('Where is order A-1001?')->text,
        function (): void {
            SupportAgent::fake([
                new ToolCall('c1', 'LookupOrder', ['order' => 'A-1001']),
                new ToolCall('c2', 'SummarizerAgent', ['task' => 'summarize']),
                'In transit.',
            ]);
            SummarizerAgent::fake(['One line.']);
        },
    );

    expect($broken)->toBe($untraced)->toBe('In transit.');
});

it('returns the same answer when a tool definition throws while tracing reads it', function (): void {
    [$untraced, $broken] = untracedAndBroken(
        fn () => (new AgentWithBrokenTool())->prompt('Where is order A-1001?')->text,
        fn () => AgentWithBrokenTool::fake([new ToolCall('c1', 'LookupOrder', ['order' => 'A-1001']), 'Done.']),
    );

    expect($broken)->toBe($untraced)->toBe('Done.');
});

it('returns the same answer after a failover', function (): void {
    $flow = fn () => (new SummarizerAgent())->prompt('notes', provider: ['openai' => 'gpt-5', 'anthropic' => 'claude-sonnet-4-6'])->text;
    $fakes = fn () => SummarizerAgent::fake(function (string $prompt, $attachments, $provider) {
        if ($provider->name() === 'openai') {
            throw RateLimitedException::forProvider('openai');
        }

        return 'Answered by the fallback.';
    });

    [$untraced, $broken] = untracedAndBroken($flow, $fakes);

    expect($broken)->toBe($untraced)->toBe('Answered by the fallback.');
});

it('streams the same text, consumed fully or abandoned', function (): void {
    $consume = static function (bool $abandon): string {
        $text = '';

        foreach ((new SummarizerAgent())->stream('notes') as $event) {
            $text .= $event instanceof \Laravel\Ai\Streaming\Events\TextDelta ? $event->delta : '';

            if ($abandon) {
                break;
            }
        }

        return $text;
    };

    [$untraced, $broken] = untracedAndBroken(fn () => $consume(false), fn () => SummarizerAgent::fake(['Streamed words.']));
    expect($broken)->toBe($untraced);

    [$untraced, $broken] = untracedAndBroken(fn () => $consume(true), fn () => SummarizerAgent::fake(['Streamed words.']));
    expect($broken)->toBe($untraced);
});

it('returns the same answer when the provider is reached over HTTP, streamed or not', function (): void {
    Config::set('ai.providers.openai.key', 'sk-synthetic');

    // Asks for the tool when tools are offered, and answers once the tool output comes back.
    $fakes = fn () => Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $output = str_contains($request->body(), 'function_call_output') || ! isset($request['tools'])
            ? [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'In transit.']]]]
            : [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'LookupOrder', 'arguments' => '{"order":"A-1001"}']];
        $response = ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return $request['stream'] ?? false
            ? Http::response('data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => $output[0]['content'][0]['text'] ?? ''])."\n\n".'data: '.json_encode(['type' => 'response.completed', 'response' => $response])."\n\n")
            : Http::response($response);
    });

    [$untraced, $broken] = untracedAndBroken(fn () => (new SupportAgent())->prompt('Where is order A-1001?', model: 'gpt-5')->text, $fakes);
    expect($broken)->toBe($untraced)->toBe('In transit.');

    $streamed = static function (): string {
        $text = '';

        foreach ((new SummarizerAgent())->stream('Where is order A-1001?', model: 'gpt-5') as $event) {
            $text .= $event instanceof \Laravel\Ai\Streaming\Events\TextDelta ? $event->delta : '';
        }

        return $text;
    };

    [$untraced, $broken] = untracedAndBroken($streamed, $fakes);
    expect($broken)->toBe($untraced)->toBe('In transit.');
});

it('passes a failing agent\'s exception through unchanged', function (): void {
    $fakes = fn () => SummarizerAgent::fake(fn () => throw new RuntimeException('The provider is down.'));
    $flow = function (): string {
        try {
            (new SummarizerAgent())->prompt('notes');
        } catch (RuntimeException $exception) {
            return $exception::class . ': ' . $exception->getMessage();
        }

        return 'no exception';
    };

    [$untraced, $broken] = untracedAndBroken($flow, $fakes);

    expect($broken)->toBe($untraced)->toBe(RuntimeException::class . ': The provider is down.');
});

it('runs a wrapped closure and returns its value, rethrowing its exception unchanged', function (): void {
    [$untraced, $broken] = untracedAndBroken(
        fn () => Langfuse::propagateAttributes(
            fn () => Langfuse::observe('wrapper', fn () => ['answer' => 42], input: ['ticket' => 'T-42'], metadata: ['bad' => NAN]),
            userId: str_repeat('x', 500),
            tags: ['ok', null, 5, ['nested']],
            metadata: ['resource' => fopen('php://memory', 'r')],
            prompt: 'not a prompt',
        ),
        fn () => null,
    );

    expect($broken)->toBe($untraced)->toBe(['answer' => 42]);

    $exception = new RuntimeException('The closure failed.');
    expect(fn () => Langfuse::observe('wrapper', fn () => throw $exception))->toThrow($exception);
});

it('returns a wrapped generator\'s items and streamed body unchanged', function (): void {
    [$untraced, $broken] = untracedAndBroken(
        function (): array {
            $items = iterator_to_array(Langfuse::observe('generator', function (): \Generator {
                yield 'a';
                yield 'b';
            }));

            $response = Langfuse::observe('download', fn () => new \Symfony\Component\HttpFoundation\StreamedResponse(function (): void {
                echo 'body';
            }));
            ob_start();
            $response->sendContent();

            return [$items, ob_get_clean()];
        },
        fn () => null,
    );

    expect($broken)->toBe($untraced)->toBe([['a', 'b'], 'body']);
});

it('ignores a garbage trace context carried into a queued job', function (): void {
    Config::set('langfuse.tracing_enabled', true);
    $context = app(Repository::class);
    $context->addHidden(QueuedTraceContext::TRACE, ['traceId' => 'not-hex', 'observationId' => ['nested'], 'sampled' => 'maybe']);
    $context->addHidden(QueuedTraceContext::PROPAGATION, 'not even an array');

    event(new ContextHydrated($context));
    SummarizerAgent::fake(['From the worker.']);

    expect((new SummarizerAgent())->prompt('notes')->text)->toBe('From the worker.');
});

it('keeps every failure inside tracing out of the app, logging instead', function (): void {
    SummarizerAgent::fake(['ok']);
    Langfuse::mask(static fn (mixed $data): never => throw new RuntimeException('The mask blew up.'));

    (new SummarizerAgent())->prompt('notes');
    app(Tracer::class)->flush();

    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('runs with garbage tracing config, and still traces', function (): void {
    Config::set('langfuse.sample_rate', 'not a number');
    Config::set('langfuse.flush_at', 'never');
    Config::set('langfuse.flush_interval', 'sometimes');
    Config::set('langfuse.timeout', 'soon');
    Config::set('langfuse.export_pause_seconds', 'a while');
    Config::set('langfuse.environment', 'Not A Valid Environment!');
    Config::set('langfuse.release', ['not', 'a', 'string']);
    $exporter = new \Lightit\Langfuse\Tests\Support\InMemoryExporter();
    app()->instance(Exporter::class, $exporter);
    app()->forgetScopedInstances();
    SummarizerAgent::fake(['ok']);

    expect((new SummarizerAgent())->prompt('notes')->text)->toBe('ok');

    app(Tracer::class)->flush();

    expect($exporter->spans())->not->toBeEmpty();
});
