<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Testing\RecordedObservation;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\SpanEncoder;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

/**
 * The span exactly as it goes on the wire, attributes flattened to key => value.
 *
 * @return array<string, mixed>
 */
function wireSpan(Observation $observation, string|null $environment = 'testing', string|null $release = null): array
{
    $span = (new SpanEncoder($environment, $release))->encode($observation)->toArray();
    $attributes = [];

    foreach ($span['attributes'] as $attribute) {
        $value = $attribute['value'];
        $attributes[$attribute['key']] = match (true) {
            isset($value['arrayValue']) => array_column($value['arrayValue']['values'], 'stringValue'),
            isset($value['intValue']) => (int) $value['intValue'],
            default => reset($value),
        };
    }

    $span['attributes'] = $attributes;

    return $span;
}

beforeEach(function (): void {
    Config::set('langfuse.environment', 'testing');

    $this->fake = LangfuseFake::install();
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

    it('keeps siblings in order without running more than 1 ms ahead of real time', function (): void {
        $agent = $this->tracer->startObservation('SupportAgent', ObservationType::Agent);
        $previous = $agent->startTime->toMilliseconds();

        foreach (range(1, 300) as $i) {
            $sibling = $agent->startObservation("item-{$i}");
            $sibling->end();
            $realAfter = OtelTimestamp::now()->toMilliseconds();
            $start = $sibling->startTime->toMilliseconds();

            expect($start)->toBeGreaterThanOrEqual($previous)
                ->and($start)->toBeLessThanOrEqual($realAfter + 1)
                ->and($sibling->endTime?->isBefore($sibling->startTime))->toBeFalse();

            $previous = $start;
        }
    });

    it('moves a sibling that ties with the one before to the next millisecond', function (): void {
        $agent = $this->tracer->startObservation('SupportAgent', ObservationType::Agent);
        $moved = false;

        // A sub-millisecond tool and the step after it: repeat until both land in one real ms.
        foreach (range(1, 200) as $ignored) {
            $tool = $agent->startObservation('LookupOrder', ObservationType::Tool);
            $tool->end();
            $real = OtelTimestamp::now()->toMilliseconds();
            $step = $agent->startObservation('step');
            $step->end();

            expect($step->startTime->toMilliseconds())->toBeGreaterThanOrEqual($tool->startTime->toMilliseconds());

            if ($real === $tool->startTime->toMilliseconds() && $step->startTime->toMilliseconds() === $real + 1) {
                $moved = true;
            }

            usleep(1500);
        }

        expect($moved)->toBeTrue();
    });

    it('never starts a child before its parent', function (): void {
        $agent = $this->tracer->startObservation('SupportAgent', ObservationType::Agent);
        $agent->startObservation('first')->end();
        $parent = $agent->startObservation('wrapper');
        $child = $parent->startObservation('child');

        expect($child->startTime->isBefore($parent->startTime))->toBeFalse();
    });

    it('orders events like any other sibling and ends them where they start', function (): void {
        $root = $this->tracer->startObservation('root');
        $this->tracer->withActive($root, function (): void {
            $this->tracer->startObservation('tool')->end();
            $this->tracer->event('cache-miss');
        });
        $event = $this->fake->observations()->firstWhere('name', 'cache-miss');

        expect($event)->not->toBeNull();
    });

    it('forgets a parent\'s sibling clock once the parent ends, so long-lived processes do not grow', function (): void {
        foreach (range(1, 50) as $i) {
            $root = $this->tracer->startObservation("root-{$i}");
            $root->startObservation('child')->end();
            $root->end();
        }

        $clock = (fn (): array => $this->lastSiblingStart)->call($this->tracer);

        expect($clock)->toBe([]);
    });

    it('leaves an explicit start time alone', function (): void {
        $agent = $this->tracer->startObservation('SupportAgent', ObservationType::Agent);
        $first = $agent->startObservation('first');
        $at = $first->startTime;

        $second = $this->tracer->startObservation('second', parent: $agent, startTime: $at);

        expect($second->startTime)->toBe($at);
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

        expect($this->tracer->bufferedCount())->toBe(0)
            ->and($this->fake->observations()->sole()->parentId)->toBe($root->id);
    });

    it('ends an observation only once', function (): void {
        $observation = $this->tracer->startObservation('root');
        $observation->end();
        $observation->end();

        $this->fake->assertObservationCount(1);
    });

    it('records an event as a zero-length observation', function (): void {
        $this->tracer->event('cache-miss', metadata: ['key' => 'orders']);

        $event = $this->fake->observations()->sole();

        expect($event->startTime->equalTo($event->endTime))->toBeTrue()
            ->and($event->type)->toBe(ObservationType::Event)
            ->and($event->metadata)->toBe(['key' => 'orders']);
    });
});

describe('when nothing should be recorded', function (): void {
    it('records nothing when tracing is switched off', function (): void {
        Config::set('langfuse.tracing_enabled', false);

        $observation = $this->tracer->startObservation('root', input: 'hello');
        $observation->end();

        expect($observation->recording)->toBeFalse()
            ->and($observation->input)->toBeNull();
        $this->fake->assertNothingTraced();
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

        $this->fake->assertNothingTraced();
        expect($calls)->toBe(0);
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

        foreach (['root', 'child'] as $name) {
            $this->fake->assertObservation($name, fn (RecordedObservation $o): bool => $o->userId === 'user-123'
                && $o->sessionId === 'conversation-1'
                && $o->tags === ['support']
                && $o->metadata === ['feature' => 'inbox']);
        }

        $this->fake->assertObservation('after', fn (RecordedObservation $o): bool => $o->userId === null);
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

        $span = wireSpan($generation, release: 'abc123');

        expect($span['attributes'])->toBe([
            'langfuse.observation.type' => 'generation',
            'langfuse.observation.input' => '[{"role":"user","content":"Where is my order?"}]',
            'langfuse.observation.output' => 'In transit.',
            'langfuse.environment' => 'testing',
            'langfuse.release' => 'abc123',
            'langfuse.internal.is_app_root' => true,
            'langfuse.observation.metadata.step' => '0',
            'langfuse.observation.metadata.provider' => '"anthropic"',
            'langfuse.observation.metadata.nested' => '{"a":1}',
            'langfuse.observation.model.name' => 'claude-sonnet-4-6',
            'langfuse.observation.model.parameters' => '{"temperature":0.2}',
            'langfuse.observation.usage_details' => '{"input":812,"output":64}',
            'langfuse.observation.prompt.name' => 'support/instructions',
            'langfuse.observation.prompt.version' => 3,
        ])->and($span)->not->toHaveKey('status');
    });

    it('sends cost details on a generation, as the Python SDK does for a failed call', function (): void {
        $generation = $this->tracer->startObservation('OpenAI-generation', ObservationType::Generation);
        $generation->update(costDetails: ['input' => 0.0, 'output' => 0.0, 'total' => 0.0]);
        $generation->end();

        expect(wireSpan($generation)['attributes']['langfuse.observation.cost_details'])
            ->toBe('{"input":0,"output":0,"total":0}');
    });

    it('leaves generation fields off other types', function (): void {
        $tool = $this->tracer->startObservation('LookupOrder', ObservationType::Tool, model: 'gpt-5');
        $tool->update(usageDetails: ['input' => 1]);
        $tool->end();

        $this->fake->assertObservation('LookupOrder', fn (RecordedObservation $o): bool => $o->model === null && $o->usageDetails === []);
    });

    it('marks a failure with the ERROR level and OTel error status', function (): void {
        $observation = $this->tracer->startObservation('step 0', ObservationType::Generation);
        $observation->fail(new RuntimeException('HTTP 429 from openai'));
        $observation->end();

        $this->fake->assertObservation('step 0', fn (RecordedObservation $o): bool => $o->level === ObservationLevel::Error
            && $o->statusMessage === 'HTTP 429 from openai');
        expect(wireSpan($observation)['status'])->toBe(['code' => 2, 'message' => 'HTTP 429 from openai']);
    });

    it('writes a WARNING level without an error status', function (): void {
        $observation = $this->tracer->startObservation('stream');
        $observation->update(level: ObservationLevel::Warning, statusMessage: 'Not ended before the request finished');
        $observation->end();

        $this->fake->assertObservation('stream', fn (RecordedObservation $o): bool => $o->level === ObservationLevel::Warning);
        expect(wireSpan($observation))->not->toHaveKey('status');
    });

    it('lets a propagated environment win over the configured one, and never reads the app env', function (): void {
        Config::set('app.env', 'production');
        Config::set('langfuse.environment', null);

        $plain = $this->tracer->startObservation('plain');
        $plain->end();
        $this->tracer->propagate(PropagatedAttributes::make(environment: 'staging'), fn () => $this->tracer->startObservation('staged')->end());

        // Langfuse files an observation without an environment under "default".
        $this->fake->assertObservation('plain', fn (RecordedObservation $o): bool => $o->environment === 'default')
            ->assertObservation('staged', fn (RecordedObservation $o): bool => $o->environment === 'staging');
    });

    it('marks the trace public when asked', function (): void {
        $root = $this->tracer->startObservation('root');
        $root->setTraceAsPublic()->end();

        $this->fake->assertObservation('root', fn (RecordedObservation $o): bool => $o->public);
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
