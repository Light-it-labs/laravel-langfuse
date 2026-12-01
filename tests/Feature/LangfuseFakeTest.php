<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Testing\RecordedObservation;
use Lightit\Langfuse\Testing\RecordedTrace;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use PHPUnit\Framework\AssertionFailedError;

function fakedTracer(): Tracer
{
    return app(Tracer::class);
}

describe('installing', function (): void {
    it('binds itself as the exporter and traces without credentials', function (): void {
        Config::set('langfuse.tracing_enabled', false);

        $fake = LangfuseFake::install();

        expect(app(Exporter::class))->toBe($fake)
            ->and(fakedTracer()->isEnabled())->toBeTrue();
    });

    it('keeps keys that are configured', function (): void {
        Config::set('langfuse.public_key', 'pk-lf-app');

        LangfuseFake::install();

        expect(Config::get('langfuse.public_key'))->toBe('pk-lf-app');
    });

    it('resets the scoped tracer, so earlier observations are not carried over', function (): void {
        $before = fakedTracer();
        $before->startObservation('stale');

        LangfuseFake::install();

        expect(fakedTracer())->not->toBe($before)
            ->and(fakedTracer()->openObservations())->toBe([]);
    });

    it('leaves content capture, the mask and the sample rate as configured', function (): void {
        Config::set('langfuse.sample_rate', 0.0);

        $fake = LangfuseFake::install();
        fakedTracer()->startObservation('root', input: 'hello')->end();

        expect(Config::boolean('langfuse.capture_content'))->toBeTrue();
        $fake->assertNothingTraced();
    });
});

describe('recording', function (): void {
    it('flushes before reading, so a test never flushes itself', function (): void {
        $fake = LangfuseFake::install();
        fakedTracer()->startObservation('root')->end();

        expect(fakedTracer()->bufferedCount())->toBe(1);

        $fake->assertObservation('root');

        expect(fakedTracer()->bufferedCount())->toBe(0);
    });

    it('decodes an observation into its read-back shape', function (): void {
        Config::set('langfuse.release', 'abc123');
        Config::set('langfuse.environment', 'testing');
        $fake = LangfuseFake::install();

        $agent = fakedTracer()->propagate(
            PropagatedAttributes::make(userId: 'user-1', sessionId: 'conversation-1', tags: ['support'], metadata: ['feature' => 'inbox'], version: 'v2', traceName: 'reply'),
            fn () => fakedTracer()->startObservation('SupportAgent', ObservationType::Agent, input: 'Where is my order?'),
        );
        $generation = fakedTracer()->startObservation(
            'step 0',
            ObservationType::Generation,
            parent: $agent,
            input: [['role' => 'user', 'content' => 'Where is my order?']],
            metadata: ['step' => 0, 'nested' => ['a' => ['b' => 1]], 'list' => [1, 2], 'nothing' => [], 'code' => '5'],
            model: 'gpt-4o',
            modelParameters: ['temperature' => 0.2, 'stop' => ['END'], 'stream' => true],
            promptName: 'support/instructions',
            promptVersion: 3,
        );
        $generation->update(output: 'In transit.', usageDetails: ['input' => 812, 'output' => 64]);
        $generation->end();
        $agent->update(output: ['answer' => 'In transit.'])->end();

        $recorded = $fake->observations()->firstWhere('name', 'step 0');

        expect($recorded)->toBeInstanceOf(RecordedObservation::class)
            ->and($recorded->toArray())->toMatchArray([
                'id' => $generation->id,
                'traceId' => $agent->traceId,
                'parentId' => $agent->id,
                'type' => 'generation',
                'level' => 'DEFAULT',
                'statusMessage' => null,
                'input' => [['role' => 'user', 'content' => 'Where is my order?']],
                'output' => 'In transit.',
                // Nested maps read back flattened to dotted keys, as Langfuse stores the Python SDK's.
                'metadata' => ['step' => 0, 'nested.a.b' => 1, 'list' => [1, 2], 'nothing' => [], 'code' => 5, 'feature' => 'inbox'],
                'model' => 'gpt-4o',
                'modelParameters' => ['temperature' => 0.2, 'stop' => '["END"]', 'stream' => 'true'],
                'usageDetails' => ['input' => 812, 'output' => 64, 'total' => 876],
                'promptName' => 'support/instructions',
                'promptVersion' => 3,
                'userId' => 'user-1',
                'sessionId' => 'conversation-1',
                'tags' => ['support'],
                'version' => 'v2',
                'environment' => 'testing',
                'release' => 'abc123',
                'traceName' => 'reply',
            ])
            ->and($recorded->type)->toBe(ObservationType::Generation)
            ->and($recorded->endTime->greaterThanOrEqualTo($recorded->startTime))->toBeTrue();
    });

    it('reads a metadata string that is itself JSON back decoded, as Langfuse 4.66+ stores it', function (): void {
        $fake = LangfuseFake::install();

        fakedTracer()->startObservation('lookup', metadata: [
            'code' => '5',
            'flag' => 'true',
            'json' => '{"a":1}',
            'text' => 'hello',
            'path' => 'C:\\Users\\file.txt',
        ])->end();

        $metadata = $fake->observations()->sole()->metadata;

        expect($metadata['code'])->toBe(5)
            ->and($metadata['flag'])->toBeTrue()
            ->and($metadata['json'])->toBe(['a' => 1])
            ->and(array_keys($metadata))->not->toContain('json.a')
            ->and($metadata['text'])->toBe('hello')
            ->and($metadata['path'])->toBe('C:\\Users\\file.txt');
    });

    it('groups observations into traces with a root and a derived name', function (): void {
        $fake = LangfuseFake::install();

        $root = fakedTracer()->startObservation('reply-to-ticket');
        $root->startObservation('SupportAgent', ObservationType::Agent)->end();
        $root->end();
        fakedTracer()->propagate(PropagatedAttributes::make(traceName: 'nightly'), fn () => fakedTracer()->startObservation('digest')->end());

        $traces = $fake->traces();

        expect($traces)->toHaveCount(2)
            ->and($traces[0])->toBeInstanceOf(RecordedTrace::class)
            ->and($traces[0]->id)->toBe($root->traceId)
            ->and($traces[0]->name())->toBe('reply-to-ticket')
            ->and($traces[0]->root()->name)->toBe('reply-to-ticket')
            ->and($traces[0]->observations()->pluck('name')->all())->toBe(['reply-to-ticket', 'SupportAgent'])
            ->and($traces[1]->name())->toBe('nightly');
    });

    it('treats the first observation whose parent was not recorded as the root of a joined trace', function (): void {
        $fake = LangfuseFake::install();

        fakedTracer()->startObservation('worker', traceId: str_repeat('ab', 16), parentObservationId: str_repeat('cd', 8))->end();

        expect($fake->traces()->sole()->root()->name)->toBe('worker');
    });

    it('ends abandoned work at WARNING with the safety net message, innermost first', function (): void {
        $fake = LangfuseFake::install();

        $agent = fakedTracer()->startObservation('SupportAgent', ObservationType::Agent);
        $agent->startObservation('step 0', ObservationType::Generation);

        $fake->assertNothingTraced();
        $fake->endOpenObservations();

        $fake->assertObservationCount(2)
            ->assertObservation('step 0', fn (RecordedObservation $o): bool => $o->level === ObservationLevel::Warning
                && $o->statusMessage === LangfuseFake::NOT_ENDED_MESSAGE)
            ->assertObservation('SupportAgent', fn (RecordedObservation $o): bool => $o->level === ObservationLevel::Warning);

        expect(fakedTracer()->openObservations())->toBe([]);
    });
});

describe('assertions', function (): void {
    beforeEach(function (): void {
        $this->fake = LangfuseFake::install();

        $agent = fakedTracer()->startObservation('SupportAgent', ObservationType::Agent);
        $agent->startObservation('LookupOrder', ObservationType::Tool)->end();
        $agent->end();
    });

    it('asserts traces, with a filter and a count', function (): void {
        $this->fake->assertTraced()
            ->assertTraced(fn (RecordedTrace $trace): bool => $trace->name() === 'SupportAgent', times: 1)
            ->assertTraced(fn (RecordedTrace $trace): bool => $trace->name() === 'other', times: 0);
    });

    it('asserts observations by name, filter and count', function (): void {
        $this->fake->assertObservation('LookupOrder')
            ->assertObservation('LookupOrder', fn (RecordedObservation $o): bool => $o->type === ObservationType::Tool)
            ->assertNoObservation('Refund')
            ->assertObservationCount(2)
            ->assertObservationCount(1, ObservationType::Agent)
            ->assertObservationCount(0, ObservationType::Generation);
    });

    it('passes the content guard when nothing carries content, and fails it when something does', function (): void {
        $this->fake->assertNoContentSent();

        fakedTracer()->startObservation('leaky', metadata: ['request' => ['messages' => ['[REDACTED]']]])->end();

        expect(fn () => $this->fake->assertNoContentSent())
            ->toThrow(AssertionFailedError::class, 'Content was sent to Langfuse by: span [leaky].');
    });

    it('fails with a dump of the recorded tree', function (): void {
        expect(fn () => $this->fake->assertObservation('Refund'))
            ->toThrow(AssertionFailedError::class, "No observation named [Refund] was recorded.\n\nRecorded:\ntrace ");

        expect($this->fake->dump())->toEndWith("[SupportAgent]\n  agent [SupportAgent]\n    tool [LookupOrder]");
    });

    it('fails assertNothingTraced and a wrong count', function (): void {
        expect(fn () => $this->fake->assertNothingTraced())->toThrow(AssertionFailedError::class, '2 observation(s) were recorded')
            ->and(fn () => $this->fake->assertObservationCount(3))->toThrow(AssertionFailedError::class, 'Expected 3 observation(s), but 2')
            ->and(fn () => $this->fake->assertTraced(times: 2))->toThrow(AssertionFailedError::class);
    });

    it('records masked content, as production would send it', function (): void {
        app(Masker::class)->using(static fn (): string => '[REDACTED]');

        fakedTracer()->startObservation('masked', input: 'Born on [DOB].')->end();

        $this->fake->assertObservation('masked', fn (RecordedObservation $o): bool => $o->input === '[REDACTED]');
    });
});
