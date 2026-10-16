<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Requests\GetProjectsRequest;
use Lightit\Langfuse\Support\LangfuseProject;
use Lightit\Langfuse\Tests\Support\FakePrompt;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Observation;
use Saloon\Exceptions\Request\Statuses\UnauthorizedException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.host', 'https://langfuse.example.test/');
    Config::set('langfuse.base_url', 'https://langfuse.example.test/');
    Config::set('langfuse.environment', 'testing');

    $this->exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $this->exporter);
    LangfuseProject::forget();
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

describe('createEvent', function (): void {
    it('records a zero-length event under the current observation', function (): void {
        Langfuse::observe('request', function (): void {
            Langfuse::createEvent('cache-miss', input: 'orders', output: 'fetched', metadata: ['key' => 'orders'], version: 'v2', level: 'WARNING', statusMessage: 'cold cache');
        });
        Langfuse::flush();

        $event = $this->exporter->span('cache-miss');
        $attributes = $event['attributes'];

        expect($event['parentSpanId'])->toBe($this->exporter->span('request')['spanId'])
            ->and($event['startTimeUnixNano'])->toBe($event['endTimeUnixNano'])
            ->and($attributes['langfuse.observation.type'])->toBe('event')
            ->and($attributes['langfuse.observation.input'])->toBe('orders')
            ->and($attributes['langfuse.observation.output'])->toBe('fetched')
            ->and($attributes['langfuse.observation.metadata.key'])->toBe('"orders"')
            ->and($attributes['langfuse.version'])->toBe('v2')
            ->and($attributes['langfuse.observation.level'])->toBe('WARNING')
            ->and($attributes['langfuse.observation.status_message'])->toBe('cold cache');
    });

    it('joins a given trace', function (): void {
        $traceId = Langfuse::createTraceId('ticket-A-1001');

        Langfuse::createEvent('joined', traceId: $traceId, parentObservationId: 'aaaaaaaaaaaaaaaa');
        Langfuse::flush();

        expect($this->exporter->span('joined'))
            ->traceId->toBe($traceId)
            ->parentSpanId->toBe('aaaaaaaaaaaaaaaa');
    });
});

describe('updating the current observation', function (): void {
    it('renames and updates a span without changing its type', function (): void {
        Langfuse::observe('draft-name', function (): void {
            Langfuse::updateCurrentSpan(name: 'final-name', output: 'done', level: 'DEBUG', version: 'v3', statusMessage: 'ok');
            Langfuse::updateCurrentSpan(name: '');
        }, as: 'tool');
        Langfuse::flush();

        $attributes = $this->exporter->span('final-name')['attributes'];

        expect($attributes['langfuse.observation.type'])->toBe('tool')
            ->and($attributes['langfuse.observation.output'])->toBe('done')
            ->and($attributes['langfuse.observation.level'])->toBe('DEBUG')
            ->and($attributes['langfuse.version'])->toBe('v3')
            ->and($attributes['langfuse.observation.status_message'])->toBe('ok');
    });

    it('turns the current observation into a generation, as Python does', function (): void {
        Langfuse::observe('llm-call', function (): void {
            Langfuse::updateCurrentGeneration(
                name: 'answer',
                model: 'gpt-test',
                modelParameters: ['temperature' => 0.2],
                usageDetails: ['input' => 4, 'output' => 6],
                costDetails: ['total' => 0.5],
                completionStartTime: new DateTimeImmutable('2026-01-02T03:04:05.123456Z'),
                prompt: new FakePrompt('support/instructions', 3),
            );
        });
        Langfuse::flush();

        $attributes = $this->exporter->span('answer')['attributes'];

        expect($attributes['langfuse.observation.type'])->toBe('generation')
            ->and($attributes['langfuse.observation.model.name'])->toBe('gpt-test')
            ->and($attributes['langfuse.observation.model.parameters'])->toBe('{"temperature":0.2}')
            ->and($attributes['langfuse.observation.usage_details'])->toBe('{"input":4,"output":6}')
            ->and($attributes['langfuse.observation.cost_details'])->toBe('{"total":0.5}')
            ->and($attributes['langfuse.observation.completion_start_time'])->toBe('"2026-01-02T03:04:05.123456Z"')
            ->and($attributes['langfuse.observation.prompt.name'])->toBe('support/instructions')
            ->and($attributes['langfuse.observation.prompt.version'])->toBe(3);
    });

    it('keeps the old merged method working', function (): void {
        Langfuse::observe('legacy', function (): void {
            Langfuse::updateCurrentObservation(output: 'done', model: 'ignored on a span');
        });
        Langfuse::flush();

        $attributes = $this->exporter->span('legacy')['attributes'];

        expect($attributes['langfuse.observation.type'])->toBe('span')
            ->and($attributes['langfuse.observation.output'])->toBe('done')
            ->and($attributes)->not->toHaveKey('langfuse.observation.model.name');
    });

    it('never lets a mask that returns null for a metadata key erase it', function (): void {
        Langfuse::mask(static fn (mixed $data): mixed => is_array($data) && array_key_exists('patient', $data)
            ? ['patient' => null, 'step' => $data['step'] ?? null]
            : $data);

        Langfuse::observe('masked-metadata', function (Observation $observation): void {
            $observation->update(metadata: ['patient' => 'kept from before']);
        }, metadata: ['patient' => '[PATIENT]', 'step' => 'triage']);
        Langfuse::flush();

        $attributes = $this->exporter->span('masked-metadata')['attributes'];

        expect($attributes['langfuse.observation.metadata.step'])->toBe('"triage"')
            ->and($attributes)->not->toHaveKey('langfuse.observation.metadata.patient');
    });

    it('records the fields Python takes on startObservation', function (): void {
        Langfuse::startObservation(
            'embed',
            as: 'embedding',
            output: [0.1, 0.2],
            level: 'ERROR',
            statusMessage: 'partial',
            completionStartTime: new DateTimeImmutable('2026-01-02T03:04:05Z'),
            usageDetails: ['input' => 8],
            costDetails: ['input' => 0.01],
            prompt: new FakePrompt('embed/query', 2),
        )->end();
        Langfuse::flush();

        $attributes = $this->exporter->span('embed')['attributes'];

        expect($attributes['langfuse.observation.output'])->toBe('[0.1,0.2]')
            ->and($attributes['langfuse.observation.level'])->toBe('ERROR')
            ->and($attributes['langfuse.observation.status_message'])->toBe('partial')
            ->and($attributes['langfuse.observation.completion_start_time'])->toBe('"2026-01-02T03:04:05.000000Z"')
            ->and($attributes['langfuse.observation.usage_details'])->toBe('{"input":8}')
            ->and($attributes['langfuse.observation.cost_details'])->toBe('{"input":0.01}')
            ->and($attributes['langfuse.observation.prompt.name'])->toBe('embed/query');
    });

    it('ignores an unknown level with a warning', function (): void {
        Log::spy();

        Langfuse::startObservation('typo', level: 'FATAL')->end();
        Langfuse::flush();

        expect($this->exporter->span('typo')['attributes'])->not->toHaveKey('langfuse.observation.level');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'FATAL'));
    });
});

describe('prompt links', function (): void {
    it('links only generation-like observations, and never a fallback', function (): void {
        $prompt = new FakePrompt('support/instructions', 3);

        Langfuse::startObservation('span', prompt: $prompt)->end();
        Langfuse::startObservation('generation', as: 'generation', prompt: $prompt)->end();
        Langfuse::startObservation('fallback', as: 'generation', prompt: new FakePrompt('support/instructions', 0, fallback: true))->end();
        Langfuse::observe('observed', fn (): null => null, as: 'generation', prompt: $prompt);
        Langfuse::startAsCurrentObservation('block', fn (): null => null, as: 'generation', prompt: $prompt);
        Langfuse::flush();

        expect($this->exporter->span('span')['attributes'])->not->toHaveKey('langfuse.observation.prompt.name')
            ->and($this->exporter->span('fallback')['attributes'])->not->toHaveKey('langfuse.observation.prompt.name');

        foreach (['generation', 'observed', 'block'] as $name) {
            expect($this->exporter->span($name)['attributes'])
                ->toMatchArray(['langfuse.observation.prompt.name' => 'support/instructions', 'langfuse.observation.prompt.version' => 3]);
        }
    });

    it('replaces the current observation\'s own prompt on entry, as Python writes it onto the current span', function (): void {
        Langfuse::observe('own-then-propagated', function (): void {
            Langfuse::propagateAttributes(fn (): null => null, prompt: new FakePrompt('support/instructions', 3));
        }, as: 'generation', prompt: new FakePrompt('own/prompt', 9));
        Langfuse::flush();

        expect($this->exporter->span('own-then-propagated')['attributes'])->toMatchArray([
            'langfuse.observation.prompt.name' => 'support/instructions',
            'langfuse.observation.prompt.version' => 3,
        ]);
    });

    it('links the generations started inside propagateAttributes, unless they link their own', function (): void {
        Langfuse::observe('current-generation', function (): void {
            Langfuse::propagateAttributes(function (): void {
                Langfuse::startObservation('inherits', as: 'generation')->end();
                Langfuse::startObservation('own', as: 'generation', prompt: new FakePrompt('own/prompt', 9))->end();
                Langfuse::startObservation('own-fallback', as: 'generation', prompt: new FakePrompt('own/prompt', 0, fallback: true))->end();
                Langfuse::startObservation('plain-span')->end();
                Langfuse::observe('retyped', fn () => Langfuse::updateCurrentGeneration(model: 'gpt-test'));
            }, prompt: new FakePrompt('support/instructions', 3));

            Langfuse::startObservation('after-scope', as: 'generation')->end();
        }, as: 'generation');
        Langfuse::flush();

        $linked = static fn (array $span): array => [
            $span['attributes']['langfuse.observation.prompt.name'] ?? null,
            $span['attributes']['langfuse.observation.prompt.version'] ?? null,
        ];

        expect($linked($this->exporter->span('current-generation')))->toBe(['support/instructions', 3])
            ->and($linked($this->exporter->span('inherits')))->toBe(['support/instructions', 3])
            ->and($linked($this->exporter->span('own')))->toBe(['own/prompt', 9])
            ->and($linked($this->exporter->span('own-fallback')))->toBe(['support/instructions', 3])
            ->and($linked($this->exporter->span('plain-span')))->toBe([null, null])
            ->and($linked($this->exporter->span('retyped')))->toBe(['support/instructions', 3])
            ->and($linked($this->exporter->span('after-scope')))->toBe([null, null]);
    });
});

describe('current ids', function (): void {
    it('are null while tracing is off, as Python has no ids to give', function (): void {
        Config::set('langfuse.tracing_enabled', false);

        Langfuse::observe('off', function (): void {
            expect(Langfuse::currentTraceId())->toBeNull()
                ->and(Langfuse::currentObservationId())->toBeNull();
        });
    });

    it('are real for a sampled-out trace, as Python keeps them', function (): void {
        Config::set('langfuse.sample_rate', 0.0);

        Langfuse::observe('sampled-out', function (Observation $observation): void {
            expect(Langfuse::currentTraceId())->toBe($observation->traceId)
                ->and(Langfuse::currentObservationId())->toBe($observation->id);
        });
    });
});

describe('getTraceUrl', function (): void {
    it('builds the URL of the current or a given trace, looking the project up once', function (): void {
        $mock = MockClient::global([
            GetProjectsRequest::class => MockResponse::make(['data' => [['id' => 'project-1', 'name' => 'Synthetic']]]),
        ]);

        $current = Langfuse::observe('request', fn (Observation $observation): array => [Langfuse::getTraceUrl(), $observation->traceId]);

        expect($current[0])->toBe("https://langfuse.example.test/project/project-1/traces/{$current[1]}")
            ->and(Langfuse::getTraceUrl('0123456789abcdef0123456789abcdef'))
            ->toBe('https://langfuse.example.test/project/project-1/traces/0123456789abcdef0123456789abcdef');

        LangfuseProject::forget();
        Langfuse::getTraceUrl('0123456789abcdef0123456789abcdef');

        $mock->assertSentCount(1);
        expect(Cache::get('langfuse.project_id.' . hash('sha256', 'https://langfuse.example.test|pk-lf-test')))->toBe('project-1');
    });

    it('gives null without a trace or without keys, and throws when the lookup fails, as Python does', function (): void {
        $mock = MockClient::global([GetProjectsRequest::class => MockResponse::make(['message' => 'Unauthorized'], 401)]);

        expect(Langfuse::getTraceUrl())->toBeNull()
            ->and(fn () => Langfuse::getTraceUrl('0123456789abcdef0123456789abcdef'))->toThrow(UnauthorizedException::class);

        Config::set('langfuse.secret_key', '');

        expect(Langfuse::getTraceUrl('0123456789abcdef0123456789abcdef'))->toBeNull();
        $mock->assertSentCount(1);
    });
});

describe('authCheck', function (): void {
    it('is true when the keys reach a project', function (): void {
        MockClient::global([GetProjectsRequest::class => MockResponse::make(['data' => [['id' => 'project-1']]])]);

        expect(Langfuse::authCheck())->toBeTrue();
    });

    it('throws when the keys have no project or are rejected, as Python does', function (int $status, array $body, string $message): void {
        MockClient::global([GetProjectsRequest::class => MockResponse::make($body, $status)]);

        expect(fn () => Langfuse::authCheck())->toThrow(Exception::class, $message);
    })->with([
        'no project' => [200, ['data' => []], 'no project found'],
        'rejected keys' => [401, ['message' => 'Unauthorized'], 'Unauthorized'],
    ]);

    it('is false when a key is missing', function (): void {
        Config::set('langfuse.public_key', '');

        expect(Langfuse::authCheck())->toBeFalse();
    });
});

describe('shutdown', function (): void {
    it('flushes what has ended and leaves open observations alone', function (): void {
        Langfuse::startObservation('ended')->end();
        $open = Langfuse::startObservation('still-open');

        Langfuse::shutdown();

        expect($this->exporter->spans())->toHaveCount(1)
            ->and($this->exporter->span('ended'))->toBeArray()
            ->and($open->isEnded())->toBeFalse();
    });
});

it('never throws for a wrongly typed propagated value', function (): void {
    Log::spy();

    $result = Langfuse::propagateAttributes(
        fn () => Langfuse::observe('typed', fn (): string => 'ran'),
        userId: ['not' => 'a string'],
        tags: ['ok', null],
        metadata: 'not a map',
    );
    Langfuse::flush();

    expect($result)->toBe('ran')
        ->and($this->exporter->span('typed')['attributes']['langfuse.trace.tags'])->toBe(['ok']);
});
