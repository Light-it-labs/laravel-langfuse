<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Facade;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Tests\Support\FakePrompt;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tests\Support\ObservedJob;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\QueuedTraceContext;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.environment', 'testing');

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);

    /**
     * Dehydrates the context here, then runs the job as a worker would: in a fresh scope, with the
     * payload hydrated into it.
     */
    $this->runInWorker = function (array|null $payload): void {
        Langfuse::flush();

        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();

        Context::hydrate($payload);
        app()->call([new ObservedJob(), 'handle']);

        Langfuse::flush();
    };
});

it('nests a job dispatched inside an observation under it, with the propagated attributes', function (): void {
    $payload = Langfuse::propagateAttributes(
        fn () => Langfuse::observe('dispatch', fn (): array|null => Context::dehydrate()),
        userId: 'user-1',
        tags: ['queued'],
        metadata: ['tenant' => 'acme'],
    );

    ($this->runInWorker)($payload);

    $dispatch = $this->exporter->span('dispatch');
    $work = $this->exporter->span('queued-work');

    expect($work['traceId'])->toBe($dispatch['traceId'])
        ->and($work['parentSpanId'])->toBe($dispatch['spanId'])
        ->and($work['attributes']['user.id'])->toBe('user-1')
        ->and($work['attributes']['langfuse.trace.tags'])->toBe(['queued'])
        ->and($work['attributes']['langfuse.trace.metadata.tenant'])->toBe('"acme"');
});

it('carries a propagated prompt into the job, linking the generations it starts', function (): void {
    $payload = Langfuse::propagateAttributes(
        fn () => Langfuse::observe('dispatch', fn (): array|null => Context::dehydrate()),
        prompt: new FakePrompt('support/instructions', 3),
    );

    Langfuse::flush();
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
    Context::hydrate($payload);
    Langfuse::startObservation('queued-generation', as: 'generation')->end();
    Langfuse::flush();

    expect($this->exporter->span('queued-generation')['attributes'])->toMatchArray([
        'langfuse.observation.prompt.name' => 'support/instructions',
        'langfuse.observation.prompt.version' => 3,
    ]);
});

it('lets a job dispatched with nothing open start its own trace, still carrying the attributes', function (): void {
    $payload = Langfuse::propagateAttributes(fn (): array|null => Context::dehydrate(), sessionId: 'session-1');

    ($this->runInWorker)($payload);

    $work = $this->exporter->span('queued-work');

    expect($work)->not->toHaveKey('parentSpanId')
        ->and($work['attributes']['session.id'])->toBe('session-1');
});

it('carries nothing when nothing is open or propagated', function (): void {
    expect(Context::dehydrate())->toBeNull();

    ($this->runInWorker)(null);

    expect($this->exporter->span('queued-work'))->not->toHaveKey('parentSpanId');
});

it('keeps the sampling verdict made at dispatch', function (float $dispatchRate, float $workerRate, bool $recorded): void {
    Config::set('langfuse.sample_rate', $dispatchRate);
    $payload = Langfuse::observe('dispatch', fn (): array|null => Context::dehydrate());

    Config::set('langfuse.sample_rate', $workerRate);
    ($this->runInWorker)($payload);

    expect(collect($this->exporter->spans())->pluck('name')->contains('queued-work'))->toBe($recorded);
})->with([
    'sampled in, worker would drop' => [1.0, 0.0, true],
    'sampled out, worker would keep' => [0.0, 1.0, false],
]);

it('stores the trace in hidden context only', function (): void {
    Langfuse::observe('dispatch', function (Observation $observation): void {
        $payload = Context::dehydrate();

        expect($payload['data'] ?? [])->toBe([])
            ->and(unserialize($payload['hidden'][QueuedTraceContext::TRACE]))->toBe([
                'traceId' => $observation->traceId,
                'observationId' => $observation->id,
                'sampled' => true,
            ]);
    });
});

it('starts a fresh trace from a malformed payload', function (): void {
    ($this->runInWorker)(['hidden' => [QueuedTraceContext::TRACE => serialize(['traceId' => 'nope'])]]);

    expect($this->exporter->span('queued-work'))->not->toHaveKey('parentSpanId');
});

describe('on the sync queue', function (): void {
    beforeEach(fn () => Config::set('queue.default', 'sync'));

    it('nests the job under the dispatching observation', function (): void {
        Langfuse::observe('dispatch', function (): void {
            ObservedJob::dispatch();
        });
        Langfuse::flush();

        $dispatch = $this->exporter->span('dispatch');
        $work = $this->exporter->span('queued-work');

        expect($work['traceId'])->toBe($dispatch['traceId'])
            ->and($work['parentSpanId'])->toBe($dispatch['spanId']);
    });

    it('leaves later top-level work in its own trace', function (): void {
        Langfuse::observe('dispatch', function (): void {
            ObservedJob::dispatch();
        });
        Langfuse::observe('later', fn (): null => null);
        Langfuse::flush();

        expect($this->exporter->span('later')['traceId'])->not->toBe($this->exporter->span('dispatch')['traceId'])
            ->and($this->exporter->span('later'))->not->toHaveKey('parentSpanId');
    });
});
