<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('app.env', 'testing');

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
    $this->tracer = app(Tracer::class);
});

describe('nesting', function (): void {
    it('starts a new trace when nothing is active, as the Python SDK does with no current span', function (): void {
        $first = $this->tracer->startObservation('first');
        $second = $this->tracer->startObservation('second');

        expect($first->parentId)->toBeNull()
            ->and($second->parentId)->toBeNull()
            ->and($first->traceId)->not->toBe($second->traceId);
    });

    it('nests under the active observation', function (): void {
        $root = $this->tracer->startObservation('root', ObservationType::Agent);

        $child = $this->tracer->withActive($root, fn () => $this->tracer->startObservation('child', ObservationType::Generation));

        expect($child->traceId)->toBe($root->traceId)
            ->and($child->parentId)->toBe($root->id)
            ->and($this->tracer->current())->toBeNull();
    });

    it('restores the previous current observation when the callback throws', function (): void {
        $root = $this->tracer->startObservation('root');

        expect(fn () => $this->tracer->withActive($root, fn () => throw new RuntimeException('boom')))
            ->toThrow(RuntimeException::class);

        expect($this->tracer->current())->toBeNull();
    });

    it('creates explicit children of a given observation', function (): void {
        $root = $this->tracer->startObservation('root');
        $tool = $root->startObservation('LookupOrder', ObservationType::Tool);

        expect($tool->parentId)->toBe($root->id)->and($tool->traceId)->toBe($root->traceId);
    });

    it('joins a trace started elsewhere', function (): void {
        $traceId = OtelIds::traceIdFromSeed('order-A-1001');

        $joined = $this->tracer->startObservation('worker', traceId: $traceId, parentObservationId: 'aaaaaaaaaaaaaaaa');

        expect($joined->traceId)->toBe('778dab4112683ffb976dfff1d7f333c9')
            ->and($joined->parentId)->toBe('aaaaaaaaaaaaaaaa');
    });

    it('ignores an invalid external trace id and starts its own trace', function (): void {
        $observation = $this->tracer->startObservation('worker', traceId: 'not-a-trace-id');

        expect(OtelIds::isTraceId($observation->traceId))->toBeTrue()
            ->and($observation->parentId)->toBeNull();
    });
});

describe('export', function (): void {
    it('buffers an observation only once it ends, and sends on flush', function (): void {
        $root = $this->tracer->startObservation('root');
        $child = $root->startObservation('child');
        $child->end();

        expect($this->tracer->bufferedCount())->toBe(1)
            ->and($this->tracer->openObservations())->toBe([$root]);

        $this->tracer->flush();

        expect($this->exporter->spans())->toHaveCount(1)
            ->and($this->exporter->span('child')['parentSpanId'])->toBe($root->id)
            ->and($this->tracer->bufferedCount())->toBe(0);
    });

    it('ends an observation only once', function (): void {
        $observation = $this->tracer->startObservation('root');
        $observation->end();
        $observation->end();
        $this->tracer->flush();

        expect($this->exporter->spans())->toHaveCount(1);
    });

    it('records an event as a zero-length observation', function (): void {
        $this->tracer->event('cache-miss', metadata: ['key' => 'orders']);
        $this->tracer->flush();

        $span = $this->exporter->span('cache-miss');

        expect($span['startTimeUnixNano'])->toBe($span['endTimeUnixNano'])
            ->and($span['attributes']['langfuse.observation.type'])->toBe('event');
    });
});

describe('when nothing should be recorded', function (): void {
    it('records nothing when tracing is switched off', function (): void {
        Config::set('langfuse.tracing_enabled', false);

        $observation = $this->tracer->startObservation('root', input: 'hello');
        $observation->end();
        $this->tracer->flush();

        expect($observation->recording)->toBeFalse()
            ->and($observation->input)->toBeNull()
            ->and($this->exporter->batches)->toBe([]);
    });

    it('records nothing while a key is missing', function (): void {
        Config::set('langfuse.secret_key', '');

        expect($this->tracer->isEnabled())->toBeFalse();
    });

    it('records nothing for a sampled-out trace, and never calls the mask for it', function (): void {
        Config::set('langfuse.sample_rate', 0.0);
        $calls = 0;
        app(Masker::class)->using(static function (mixed $data) use (&$calls): mixed {
            $calls++;

            return $data;
        });

        $observation = $this->tracer->startObservation('root', input: 'hello');
        $observation->update(output: 'bye');
        $observation->end();
        $this->tracer->flush();

        expect($this->exporter->batches)->toBe([])->and($calls)->toBe(0);
    });

    it('gives every observation of a trace the same sampling verdict', function (): void {
        Config::set('langfuse.sample_rate', 0.5);

        foreach (range(1, 20) as $ignored) {
            $root = $this->tracer->startObservation('root');
            $child = $root->startObservation('child');

            expect($child->recording)->toBe($root->recording);
        }
    });
});

describe('propagated attributes', function (): void {
    it('stamps the current observation and every one started inside, then restores', function (): void {
        $root = $this->tracer->startObservation('root');

        $this->tracer->withActive($root, fn () => $this->tracer->propagate(
            PropagatedAttributes::make(userId: 'user-123', sessionId: 'conversation-1', tags: ['support'], metadata: ['feature' => 'inbox']),
            fn () => $this->tracer->startObservation('child')->end(),
        ));
        $after = $this->tracer->startObservation('after');
        $root->end();
        $after->end();
        $this->tracer->flush();

        foreach (['root', 'child'] as $name) {
            expect($this->exporter->span($name)['attributes'])
                ->toMatchArray([
                    'user.id' => 'user-123',
                    'session.id' => 'conversation-1',
                    'langfuse.trace.tags' => ['support'],
                    'langfuse.trace.metadata.feature' => '"inbox"',
                ]);
        }

        expect($this->exporter->span('after')['attributes'])->not->toHaveKey('user.id');
    });
});

describe('deferred work', function (): void {
    it('lets work that starts later claim a reserved parent once', function (): void {
        $wrapper = $this->tracer->startObservation('reply-to-ticket');
        $this->tracer->reserveParent('invocation-1', $wrapper);

        expect($this->tracer->claimReservedParent('invocation-1'))->toBe($wrapper)
            ->and($this->tracer->claimReservedParent('invocation-1'))->toBeNull();
    });

    it('carries the parent\'s trace attributes to a child started after the scope closed', function (): void {
        $wrapper = $this->tracer->propagate(
            PropagatedAttributes::make(userId: 'user-123'),
            fn () => $this->tracer->startObservation('reply-to-ticket'),
        );

        $agent = $this->tracer->startObservation('SupportAgent', ObservationType::Agent, parent: $wrapper);

        expect($agent->propagated->userId)->toBe('user-123');
    });
});

describe('encoding', function (): void {
    it('renders a generation as the Python SDK would', function (): void {
        Config::set('langfuse.release', 'abc123');

        $generation = $this->tracer->startObservation(
            'SupportAgent',
            ObservationType::Generation,
            input: [['role' => 'user', 'content' => 'Where is my order?']],
            metadata: ['step' => 0, 'provider' => 'anthropic', 'nested' => ['a' => 1]],
            model: 'claude-sonnet-4-6',
            modelParameters: ['temperature' => 0.2],
            promptName: 'support/instructions',
            promptVersion: 3,
        );
        $generation->update(output: 'In transit.', usageDetails: ['input' => 812, 'output' => 64]);
        $generation->end();
        $this->tracer->flush();

        $span = $this->exporter->span('SupportAgent');

        expect($span['attributes'])->toBe([
            'langfuse.observation.type' => 'generation',
            'langfuse.observation.input' => '[{"role":"user","content":"Where is my order?"}]',
            'langfuse.observation.output' => 'In transit.',
            'langfuse.observation.metadata' => '{"step":0,"provider":"anthropic","nested":{"a":1}}',
            'langfuse.environment' => 'testing',
            'langfuse.release' => 'abc123',
            'langfuse.observation.model.name' => 'claude-sonnet-4-6',
            'langfuse.observation.model.parameters' => '{"temperature":0.2}',
            'langfuse.observation.usage_details' => '{"input":812,"output":64}',
            'langfuse.observation.prompt.name' => 'support/instructions',
            'langfuse.observation.prompt.version' => 3,
        ])->and($span)->not->toHaveKey('status');
    });

    it('leaves generation fields off other types', function (): void {
        $tool = $this->tracer->startObservation('LookupOrder', ObservationType::Tool, model: 'gpt-5');
        $tool->update(usageDetails: ['input' => 1]);
        $tool->end();
        $this->tracer->flush();

        expect($this->exporter->span('LookupOrder')['attributes'])
            ->not->toHaveKey('langfuse.observation.model.name')
            ->not->toHaveKey('langfuse.observation.usage_details');
    });

    it('marks a failure with the ERROR level and OTel error status', function (): void {
        $observation = $this->tracer->startObservation('step 0', ObservationType::Generation);
        $observation->fail(new RuntimeException('HTTP 429 from openai'));
        $observation->end();
        $this->tracer->flush();

        $span = $this->exporter->span('step 0');

        expect($span['attributes'])->toMatchArray([
            'langfuse.observation.level' => 'ERROR',
            'langfuse.observation.status_message' => 'HTTP 429 from openai',
        ])->and($span['status'])->toBe(['code' => 2, 'message' => 'HTTP 429 from openai']);
    });

    it('writes a WARNING level without an error status', function (): void {
        $observation = $this->tracer->startObservation('stream');
        $observation->update(level: ObservationLevel::Warning, statusMessage: 'Not ended before the request finished');
        $observation->end();
        $this->tracer->flush();

        expect($this->exporter->span('stream')['attributes']['langfuse.observation.level'])->toBe('WARNING')
            ->and($this->exporter->span('stream'))->not->toHaveKey('status');
    });

    it('lets a propagated environment win over the configured one, and drops an invalid app env', function (): void {
        Config::set('app.env', 'Production Server');

        $plain = $this->tracer->startObservation('plain');
        $plain->end();
        $this->tracer->propagate(PropagatedAttributes::make(environment: 'staging'), fn () => $this->tracer->startObservation('staged')->end());
        $this->tracer->flush();

        expect($this->exporter->span('plain')['attributes'])->not->toHaveKey('langfuse.environment')
            ->and($this->exporter->span('staged')['attributes']['langfuse.environment'])->toBe('staging');
    });

    it('marks the trace public when asked', function (): void {
        $root = $this->tracer->startObservation('root');
        $root->setTraceAsPublic()->end();
        $this->tracer->flush();

        expect($this->exporter->span('root')['attributes']['langfuse.trace.public'])->toBeTrue();
    });
});

describe('masking', function (): void {
    it('masks input, output and metadata as they are written, never propagated attributes', function (): void {
        app(Masker::class)->using(static fn (mixed $data): mixed => is_array($data) ? array_map(static fn (): string => '[REDACTED]', $data) : '[REDACTED]');

        $observation = $this->tracer->propagate(
            PropagatedAttributes::make(userId: 'user-123'),
            fn () => $this->tracer->startObservation('root', input: 'Born on [DOB].', metadata: ['email' => '[EMAIL]']),
        );
        $observation->update(output: 'Call [PHONE].');

        expect($observation->input)->toBe('[REDACTED]')
            ->and($observation->output)->toBe('[REDACTED]')
            ->and($observation->metadata)->toBe(['email' => '[REDACTED]'])
            ->and($observation->propagated->userId)->toBe('user-123');
    });

    it('resolves a mask class from config', function (): void {
        Config::set('langfuse.mask', UppercaseMask::class);
        app()->forgetInstance(Masker::class);
        app()->forgetScopedInstances();

        $observation = app(Tracer::class)->startObservation('root', input: 'quiet');

        expect($observation->input)->toBe('QUIET');
    });
});

final class UppercaseMask
{
    public function __invoke(mixed $data): mixed
    {
        return is_string($data) ? strtoupper($data) : $data;
    }
}
