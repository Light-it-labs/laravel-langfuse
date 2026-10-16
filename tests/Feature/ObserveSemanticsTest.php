<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Generator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\Tracer;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.environment', 'testing');

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
});

describe('a returned generator', function (): void {
    it('keeps the observation open until the generator finishes, nesting its work under it', function (): void {
        Config::set('langfuse.capture_content', true);

        $chunks = Langfuse::observe('stream-answer', function (): Generator {
            yield Langfuse::observe('first-chunk', fn (): string => 'Hello ');
            yield 'there';
        });

        $tracer = app(Tracer::class);

        expect($tracer->openObservations()[0]->name)->toBe('stream-answer')
            ->and($tracer->current())->toBeNull();

        expect(iterator_to_array($chunks, false))->toBe(['Hello ', 'there'])
            ->and($tracer->openObservations())->toBe([]);

        Langfuse::flush();
        $wrapper = $this->exporter->span('stream-answer');

        expect($this->exporter->span('first-chunk')['parentSpanId'])->toBe($wrapper['spanId'])
            ->and($wrapper['attributes']['langfuse.observation.output'])->toBe('Hello there')
            ->and($wrapper['attributes'])->not->toHaveKey('langfuse.observation.level');
    });

    it('wraps a generator the closure returns as well as one it is', function (): void {
        Config::set('langfuse.capture_content', true);

        $numbers = (static function (): Generator {
            yield 'a' => 1;
            yield 'b' => 2;

            return 'done';
        })();

        $wrapped = Langfuse::observe('numbers', fn (): Generator => $numbers);

        expect(iterator_to_array($wrapped))->toBe(['a' => 1, 'b' => 2])
            ->and($wrapped->getReturn())->toBe('done');

        Langfuse::flush();

        expect($this->exporter->span('numbers')['attributes']['langfuse.observation.output'])->toBe('[1,2]');
    });

    it('passes values sent into the generator through', function (): void {
        $echo = Langfuse::observe('echo', function (): Generator {
            $received = yield 'ready';

            yield "got {$received}";
        });

        expect($echo->current())->toBe('ready')
            ->and($echo->send('ping'))->toBe('got ping');
    });

    it('marks the observation ERROR when the generator fails mid-way and rethrows', function (): void {
        $thrown = new RuntimeException('Synthetic stream failure');

        $failing = Langfuse::observe('failing-stream', function () use ($thrown): Generator {
            yield 'partial';

            throw $thrown;
        });

        try {
            iterator_to_array($failing);
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($thrown);
        }

        Langfuse::flush();
        $span = $this->exporter->span('failing-stream');

        expect($span['attributes']['langfuse.observation.level'])->toBe('ERROR')
            ->and($span['attributes']['langfuse.observation.status_message'])->toBe('Synthetic stream failure')
            ->and($span['attributes'])->not->toHaveKey('langfuse.observation.output');
    });

    it('ends an abandoned generator once, with what it had produced', function (): void {
        Config::set('langfuse.capture_content', true);

        $chunks = Langfuse::observe('abandoned', function (): Generator {
            yield 'one ';
            yield 'two';
        });

        foreach ($chunks as $chunk) {
            break;
        }

        unset($chunks, $chunk);
        Langfuse::flush();
        $span = $this->exporter->span('abandoned');

        expect(app(Tracer::class)->openObservations())->toBe([])
            ->and($span['attributes']['langfuse.observation.output'])->toBe('one ')
            ->and($span['attributes'])->not->toHaveKey('langfuse.observation.level');
    });

    it('keeps the attributes propagated at return for work done after the scope closed', function (): void {
        $chunks = Langfuse::propagateAttributes(
            fn () => Langfuse::observe('scoped-stream', function (): Generator {
                yield Langfuse::observe('late-child', fn (): string => 'x');
            }),
            userId: 'user-1',
        );

        iterator_to_array($chunks);
        Langfuse::flush();

        expect($this->exporter->span('late-child')['attributes']['user.id'])->toBe('user-1')
            ->and(app(Tracer::class)->propagation()->userId)->toBeNull();
    });
});

describe('a returned streamed response', function (): void {
    it('keeps the observation open until the body is sent, nesting the body work under it', function (): void {
        Config::set('langfuse.capture_content', true);

        $response = Langfuse::observe('download', fn (): StreamedResponse => new StreamedResponse(function (): void {
            echo Langfuse::observe('render-row', fn (): string => 'row-1;');
            echo 'row-2;';
        }));

        expect(app(Tracer::class)->openObservations()[0]->name)->toBe('download');

        ob_start();
        $response->sendContent();
        $body = ob_get_clean();

        Langfuse::flush();
        $download = $this->exporter->span('download');

        expect($body)->toBe('row-1;row-2;')
            ->and(app(Tracer::class)->openObservations())->toBe([])
            ->and($this->exporter->span('render-row')['parentSpanId'])->toBe($download['spanId'])
            ->and($download['attributes']['langfuse.observation.output'])->toBe('row-1;row-2;');
    });

    it('marks the observation ERROR when the body fails', function (): void {
        $response = Langfuse::observe('broken-download', fn (): StreamedResponse => new StreamedResponse(
            fn () => throw new LogicException('Synthetic body failure'),
        ));

        ob_start();

        try {
            $response->sendContent();
        } catch (LogicException) {
        } finally {
            ob_end_clean();
        }

        Langfuse::flush();

        expect($this->exporter->span('broken-download')['attributes']['langfuse.observation.level'])->toBe('ERROR');
    });
});

describe('observe options', function (): void {
    it('lets captureOutput override the content capture setting per call', function (): void {
        Config::set('langfuse.capture_content', false);
        Langfuse::observe('forced-on', fn (): string => 'kept', captureOutput: true);

        Config::set('langfuse.capture_content', true);
        Langfuse::observe('forced-off', fn (): string => 'left out', captureOutput: false);

        Langfuse::flush();

        expect($this->exporter->span('forced-on')['attributes']['langfuse.observation.output'])->toBe('kept')
            ->and($this->exporter->span('forced-off')['attributes'])->not->toHaveKey('langfuse.observation.output');
    });

    it('records the fields Python takes up front', function (): void {
        Langfuse::observe(
            'answer',
            fn (): null => null,
            as: 'generation',
            output: 'explicit output',
            level: 'WARNING',
            statusMessage: 'slow provider',
            model: 'gpt-test',
            usageDetails: ['input' => 3, 'output' => 5],
            costDetails: ['total' => 0.25],
        );
        Langfuse::flush();

        $attributes = $this->exporter->span('answer')['attributes'];

        expect($attributes['langfuse.observation.output'])->toBe('explicit output')
            ->and($attributes['langfuse.observation.level'])->toBe('WARNING')
            ->and($attributes['langfuse.observation.status_message'])->toBe('slow provider')
            ->and($attributes['langfuse.observation.model.name'])->toBe('gpt-test')
            ->and($attributes['langfuse.observation.usage_details'])->toBe('{"input":3,"output":5}')
            ->and($attributes['langfuse.observation.cost_details'])->toBe('{"total":0.25}');
    });

    it('records an observed event as a span, as Python rejects it', function (): void {
        Log::spy();

        Langfuse::observe('not-an-event', fn (): null => null, as: 'event');
        Langfuse::flush();

        expect($this->exporter->span('not-an-event')['attributes']['langfuse.observation.type'])->toBe('span');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'event'));
    });

    it('records the exception class when its message is empty', function (): void {
        try {
            Langfuse::observe('silent-failure', fn () => throw new RuntimeException());
        } catch (RuntimeException) {
        }

        Langfuse::flush();

        expect($this->exporter->span('silent-failure')['attributes']['langfuse.observation.status_message'])->toBe('RuntimeException');
    });
});

describe('startAsCurrentObservation', function (): void {
    it('makes the observation current, ends it after, and never records the return value', function (): void {
        Config::set('langfuse.capture_content', true);

        $result = Langfuse::startAsCurrentObservation('block', function (Observation $block): string {
            expect(Langfuse::currentObservationId())->toBe($block->id);

            Langfuse::observe('inside', fn (): null => null);

            return 'returned';
        }, as: 'chain', input: 'question');

        Langfuse::flush();
        $block = $this->exporter->span('block');

        expect($result)->toBe('returned')
            ->and($block['attributes']['langfuse.observation.type'])->toBe('chain')
            ->and($block['attributes']['langfuse.observation.input'])->toBe('question')
            ->and($block['attributes'])->not->toHaveKey('langfuse.observation.output')
            ->and($this->exporter->span('inside')['parentSpanId'])->toBe($block['spanId']);
    });

    it('leaves the observation open with endOnExit false', function (): void {
        $open = Langfuse::startAsCurrentObservation('kept-open', fn (Observation $observation): Observation => $observation, endOnExit: false);

        expect($open->isEnded())->toBeFalse()
            ->and(Langfuse::currentObservationId())->toBeNull();

        $open->end();
        Langfuse::flush();

        expect($this->exporter->span('kept-open'))->toBeArray();
    });

    it('records an escaping exception as OpenTelemetry does, and rethrows it', function (): void {
        $thrown = new RuntimeException('Synthetic block failure');

        try {
            Langfuse::startAsCurrentObservation('failing-block', fn () => throw $thrown);
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($thrown);
        }

        Langfuse::flush();
        $span = $this->exporter->span('failing-block');

        expect($span['attributes']['langfuse.observation.level'])->toBe('ERROR')
            ->and($span['attributes']['langfuse.observation.status_message'])->toBe('RuntimeException: Synthetic block failure');
    });
});

describe('from an observation', function (): void {
    it('nests observe, startAsCurrentObservation, startObservation and createEvent under it, whatever is current', function (): void {
        $parent = Langfuse::startObservation('parent');

        Langfuse::observe('current', function () use ($parent): void {
            $parent->observe('observed-child', fn (): null => null, as: 'tool');
            $parent->startAsCurrentObservation('block-child', fn (): null => null);
            $parent->startObservation('started-child', as: 'retriever')->end();
            $parent->startObservation('event-child', as: 'event');
            $parent->createEvent('created-event', output: 'cache hit');
        });

        $parent->end();
        Langfuse::flush();

        foreach (['observed-child', 'block-child', 'started-child', 'event-child', 'created-event'] as $name) {
            expect($this->exporter->span($name)['parentSpanId'])->toBe($parent->id);
        }

        $event = $this->exporter->span('created-event');

        expect($event['attributes']['langfuse.observation.type'])->toBe('event')
            ->and($event['attributes']['langfuse.observation.output'])->toBe('cache hit')
            ->and($event['startTimeUnixNano'])->toBe($event['endTimeUnixNano'])
            ->and($this->exporter->span('event-child')['attributes']['langfuse.observation.type'])->toBe('event');
    });
});
