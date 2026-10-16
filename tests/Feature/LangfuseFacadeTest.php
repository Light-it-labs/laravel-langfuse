<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.environment', 'testing');

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
});

describe('observe', function (): void {
    it('makes the observation current, nests inner calls under it and returns the callback value', function (): void {
        $result = Langfuse::observe('handle-order', function (Observation $outer): string {
            expect(Langfuse::currentObservationId())->toBe($outer->id)
                ->and(Langfuse::currentTraceId())->toBe($outer->traceId);

            return Langfuse::observe('lookup', fn (): string => 'shipped', as: ObservationType::Retriever);
        }, as: 'agent');

        Langfuse::flush();

        $outer = $this->exporter->span('handle-order');
        $inner = $this->exporter->span('lookup');

        expect($result)->toBe('shipped')
            ->and(Langfuse::currentObservationId())->toBeNull()
            ->and($outer)->not->toHaveKey('parentSpanId')
            ->and($outer['attributes']['langfuse.observation.type'])->toBe('agent')
            ->and($inner['traceId'])->toBe($outer['traceId'])
            ->and($inner['parentSpanId'])->toBe($outer['spanId'])
            ->and($inner['attributes']['langfuse.observation.type'])->toBe('retriever');
    });

    it('opens a separate trace per top-level call', function (): void {
        $first = Langfuse::observe('first', fn (Observation $observation): string => $observation->traceId);
        $second = Langfuse::observe('second', fn (Observation $observation): string => $observation->traceId);

        expect($first)->not->toBe($second);
    });

    it('marks the observation ERROR, ends it and rethrows the same exception', function (): void {
        $thrown = new RuntimeException('Synthetic failure for order A-1001');

        try {
            Langfuse::observe('failing', fn () => throw $thrown);
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($thrown);
        }

        Langfuse::flush();
        $span = $this->exporter->span('failing');

        expect($span['attributes']['langfuse.observation.level'])->toBe('ERROR')
            ->and($span['attributes']['langfuse.observation.status_message'])->toBe('Synthetic failure for order A-1001')
            ->and($span['status']['code'])->toBe(2)
            ->and(Langfuse::currentObservationId())->toBeNull();
    });

    it('writes no level when the callback succeeds', function (): void {
        Langfuse::observe('fine', fn (): int => 1);
        Langfuse::flush();

        expect($this->exporter->span('fine')['attributes'])->not->toHaveKey('langfuse.observation.level');
    });

    it('falls back to a span with a warning on an unknown type', function (): void {
        Log::spy();

        Langfuse::observe('typo', fn (): null => null, as: 'agnet');
        Langfuse::flush();

        expect($this->exporter->span('typo')['attributes']['langfuse.observation.type'])->toBe('span');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'agnet'));
    });

    it('joins an external trace under a given parent', function (): void {
        $traceId = Langfuse::createTraceId('ticket-A-1001');

        Langfuse::observe('joined', fn (): null => null, traceId: $traceId, parentObservationId: 'aaaaaaaaaaaaaaaa');
        Langfuse::flush();

        $span = $this->exporter->span('joined');

        expect($span['traceId'])->toBe($traceId)->and($span['parentSpanId'])->toBe('aaaaaaaaaaaaaaaa');
    });

    it('never flushes on its own', function (): void {
        Langfuse::observe('buffered', fn (): null => null);

        expect($this->exporter->batches)->toBe([]);
    });
});

describe('content', function (): void {
    it('records explicit input and output even with content capture off', function (): void {
        Config::set('langfuse.capture_content', false);

        Langfuse::observe('explicit', function (Observation $observation): string {
            $observation->update(output: 'explicit output');

            return 'returned value';
        }, input: 'explicit input', metadata: ['step' => 'triage']);
        Langfuse::flush();

        $attributes = $this->exporter->span('explicit')['attributes'];

        expect($attributes['langfuse.observation.input'])->toBe('explicit input')
            ->and($attributes['langfuse.observation.output'])->toBe('explicit output')
            ->and($attributes['langfuse.observation.metadata.step'])->toBe('"triage"');
    });

    it('leaves the return value out when content capture is off', function (): void {
        Config::set('langfuse.capture_content', false);

        Langfuse::observe('implicit', fn (): string => 'returned value');
        Langfuse::flush();

        expect($this->exporter->span('implicit')['attributes'])->not->toHaveKey('langfuse.observation.output');
    });

    it('records the return value as output when content capture is on', function (): void {
        Config::set('langfuse.capture_content', true);

        Langfuse::observe('captured', fn (): array => ['status' => 'shipped']);
        Langfuse::flush();

        expect($this->exporter->span('captured')['attributes']['langfuse.observation.output'])->toBe('{"status":"shipped"}');
    });

    it('masks content through the registered mask', function (): void {
        Langfuse::mask(fn (mixed $data): mixed => is_string($data) ? '[REDACTED]' : $data);

        Langfuse::observe('masked', fn (): null => null, input: 'Synthetic name [PATIENT]');
        Langfuse::flush();

        expect($this->exporter->span('masked')['attributes']['langfuse.observation.input'])->toBe('[REDACTED]');
    });

    it('updates the current observation', function (): void {
        Langfuse::observe('updated', function (): void {
            Langfuse::updateCurrentObservation(output: 'done', metadata: ['rows' => 3]);
            Langfuse::setCurrentTraceAsPublic();
        });
        Langfuse::updateCurrentObservation(output: 'ignored with nothing current');
        Langfuse::flush();

        $attributes = $this->exporter->span('updated')['attributes'];

        expect($attributes['langfuse.observation.output'])->toBe('done')
            ->and($attributes['langfuse.trace.public'])->toBeTrue();
    });
});

describe('propagateAttributes', function (): void {
    it('stamps the current observation and everything started inside, then restores the outer scope', function (): void {
        Langfuse::observe('root', function (): void {
            Langfuse::propagateAttributes(
                function (): void {
                    Langfuse::propagateAttributes(
                        fn () => Langfuse::observe('inner', fn (): null => null),
                        sessionId: 'session-2',
                        tags: ['beta', 'support'],
                        metadata: ['region' => 'eu', 'tier' => 'gold'],
                    );

                    Langfuse::observe('after-inner', fn (): null => null);
                },
                userId: 'user-1',
                sessionId: 'session-1',
                tags: ['support'],
                metadata: ['tenant' => 'acme', 'region' => 'us'],
            );

            Langfuse::observe('outside', fn (): null => null);
        });
        Langfuse::flush();

        $root = $this->exporter->span('root')['attributes'];
        $inner = $this->exporter->span('inner')['attributes'];
        $after = $this->exporter->span('after-inner')['attributes'];
        $outside = $this->exporter->span('outside')['attributes'];

        expect($root['user.id'])->toBe('user-1')
            ->and($inner['user.id'])->toBe('user-1')
            ->and($inner['session.id'])->toBe('session-2')
            ->and($inner['langfuse.trace.tags'])->toBe(['support', 'beta'])
            ->and($inner['langfuse.trace.metadata.tenant'])->toBe('"acme"')
            ->and($inner['langfuse.trace.metadata.region'])->toBe('"eu"')
            ->and($inner['langfuse.trace.metadata.tier'])->toBe('"gold"')
            ->and($after['session.id'])->toBe('session-1')
            ->and($after['langfuse.trace.metadata.region'])->toBe('"us"')
            ->and($after)->not->toHaveKey('langfuse.trace.metadata.tier')
            ->and($outside)->not->toHaveKey('user.id');
    });

    it('returns the callback value and works with no active observation', function (): void {
        $result = Langfuse::propagateAttributes(
            fn () => Langfuse::observe('child', fn (): string => 'ok'),
            userId: 'user-1',
            traceName: 'checkout',
            version: 'v2',
        );
        Langfuse::flush();

        $attributes = $this->exporter->span('child')['attributes'];

        expect($result)->toBe('ok')
            ->and($attributes['user.id'])->toBe('user-1')
            ->and($attributes['langfuse.trace.name'])->toBe('checkout')
            ->and($attributes['langfuse.version'])->toBe('v2');
    });

    it('drops invalid values with a warning and keeps the valid ones', function (): void {
        Log::spy();

        Langfuse::propagateAttributes(
            fn () => Langfuse::observe('validated', fn (): null => null),
            userId: str_repeat('u', 201),
            sessionId: 'session-1',
            metadata: ['ok' => 'fine', 'long' => str_repeat('b', 199)],
            environment: 'Production',
        );
        Langfuse::flush();

        $attributes = $this->exporter->span('validated')['attributes'];

        expect($attributes)->not->toHaveKey('user.id')
            ->and($attributes['session.id'])->toBe('session-1')
            ->and($attributes['langfuse.trace.metadata.ok'])->toBe('"fine"')
            ->and($attributes)->not->toHaveKey('langfuse.trace.metadata.long')
            ->and($attributes['langfuse.environment'])->toBe('testing');
        Log::shouldHaveReceived('warning')->times(3);
    });
});

describe('trace ids', function (): void {
    it('derives a seeded trace id as the Python SDK does', function (): void {
        expect(Langfuse::createTraceId('order-A-1001'))->toBe('778dab4112683ffb976dfff1d7f333c9')
            ->and(Langfuse::createTraceId('order-A-1001'))->toBe(substr(hash('sha256', 'order-A-1001'), 0, 32));
    });

    it('creates a random trace id without a seed', function (): void {
        expect(Langfuse::createTraceId())->toMatch('/^[0-9a-f]{32}$/')
            ->not->toBe(Langfuse::createTraceId());
    });

    it('reports no current ids outside any observation', function (): void {
        expect(Langfuse::currentTraceId())->toBeNull()->and(Langfuse::currentObservationId())->toBeNull();
    });
});

describe('returned streams', function (): void {
    it('keeps the wrapper open until the stream completes and reserves it as the stream parent', function (): void {
        Config::set('langfuse.capture_content', true);

        $stream = new StreamableAgentResponse('invocation-1', fn () => yield from [
            new TextDelta('delta-1', 'message-1', 'Hello ', 1),
            new TextDelta('delta-2', 'message-1', 'there', 1),
        ], new Meta('openai', 'gpt-test'));

        $returned = Langfuse::observe('chat', fn (): StreamableAgentResponse => $stream);
        $tracer = app(Tracer::class);
        $wrapper = $tracer->openObservations()[0];

        expect($returned)->toBe($stream)
            ->and($wrapper->name)->toBe('chat')
            ->and($wrapper->isEnded())->toBeFalse()
            ->and($tracer->current())->toBeNull();

        expect($tracer->claimReservedParent('invocation-1'))->toBe($wrapper);

        iterator_to_array($stream);
        Langfuse::flush();

        expect($wrapper->isEnded())->toBeTrue()
            ->and($this->exporter->span('chat')['attributes']['langfuse.observation.output'])->toBe('Hello there');
    });

    it('hands the scope in force at return to the run that claims the wrapper later', function (): void {
        $stream = new StreamableAgentResponse('invocation-3', fn () => yield from [], new Meta());

        Langfuse::propagateAttributes(
            fn () => Langfuse::observe('chat', fn (): StreamableAgentResponse => $stream),
            userId: 'user-1',
        );

        $tracer = app(Tracer::class);
        $agent = $tracer->startObservation('agent', ObservationType::Agent, parent: $tracer->claimReservedParent('invocation-3'));
        $agent->end();
        iterator_to_array($stream);
        Langfuse::flush();

        $chat = $this->exporter->span('chat');
        $span = $this->exporter->span('agent');

        expect($span['parentSpanId'])->toBe($chat['spanId'])
            ->and($span['attributes']['user.id'])->toBe('user-1');
    });

    it('ends at once when the stream was consumed inside the callback', function (): void {
        $stream = new StreamableAgentResponse('invocation-2', fn () => yield from [], new Meta());

        Langfuse::observe('consumed', function () use ($stream): StreamableAgentResponse {
            iterator_to_array($stream);

            return $stream;
        });

        expect(app(Tracer::class)->openObservations())->toBe([]);
    });
});

describe('fake', function (): void {
    it('delegates to the testing fake once it exists', function (): void {
        if (class_exists('Lightit\\Langfuse\\Testing\\LangfuseFake')) {
            expect(Langfuse::fake())->toBeObject();

            return;
        }

        expect(fn () => Langfuse::fake())->toThrow(\LogicException::class);
    });
});

describe('returned streams that fail', function (): void {
    it('marks the wrapper ERROR when the stream it returned fails, as Python marks a failing generator', function (): void {
        \Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent::fake(
            fn () => throw \Laravel\Ai\Exceptions\RateLimitedException::forProvider('openai'),
        );

        $stream = Langfuse::observe('chat', fn () => (new \Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent())->stream('notes'));

        expect(fn () => iterator_to_array($stream))->toThrow(\Laravel\Ai\Exceptions\RateLimitedException::class);

        Langfuse::flush();
        $wrapper = $this->exporter->span('chat');

        expect($wrapper['attributes']['langfuse.observation.level'] ?? null)->toBe('ERROR')
            ->and($wrapper['status']['code'] ?? null)->toBe(2)
            ->and(app(Tracer::class)->openObservations())->toBe([]);
    });
});
