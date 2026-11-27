<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Requests\CreateScoresRequest;
use Lightit\Langfuse\Scores\ScoreDataType;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Testing\RecordedScore;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\Tracer;
use PHPUnit\Framework\AssertionFailedError;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Ports of the Python SDK 5.0.2's score tests: `create_score` in
 * `tests/unit/test_score_consumer.py` and `test_resource_manager.py`, and the span environment
 * cases in `tests/unit/test_propagate_attributes.py`. The e2e cases are in tests/E2e/ScoresTest.php.
 */

const TRACE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const OBSERVATION_B = 'bbbbbbbbbbbbbbbb';

/**
 * Every score body sent to Langfuse, in order.
 *
 * @return list<array<string, mixed>>
 */
function sentScores(MockClient $mock): array
{
    $scores = [];

    foreach ($mock->getRecordedResponses() as $response) {
        $pending = $response->getPendingRequest();
        assert($pending instanceof PendingRequest);
        $scores = [...$scores, ...json_decode((string) $pending->body()?->all(), true, flags: JSON_THROW_ON_ERROR)];
    }

    return $scores;
}

function scoreMock(): MockClient
{
    return MockClient::global([CreateScoresRequest::class => MockResponse::make(['message' => 'Accepted'], 202)]);
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'http://langfuse.test');
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.environment', 'staging');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
    Date::useDefault();
});

describe('createScore', function (): void {
    it('posts to the scores endpoint', function (): void {
        $mock = scoreMock();

        Langfuse::createScore(
            name: 'accuracy',
            value: 0.9,
            traceId: TRACE_A,
            observationId: OBSERVATION_B,
            scoreId: 'score-1',
            dataType: 'NUMERIC',
            comment: 'fine',
            configId: 'config-1',
            metadata: 'not a dict',
            timestamp: CarbonImmutable::parse('2026-01-02 03:04:05', 'UTC'),
        );
        Langfuse::createScore(name: 'session-score', value: 'good', sessionId: 'session-1');
        Langfuse::flush();

        expect($mock->getLastPendingRequest()?->getUrl())->toBe('http://langfuse.test/api/public/scores');
        $sent = sentScores($mock);
        expect($sent[0])->toBe([
            'id' => 'score-1',
            'traceId' => TRACE_A,
            'observationId' => OBSERVATION_B,
            'name' => 'accuracy',
            'value' => 0.9,
            'comment' => 'fine',
            'environment' => 'staging',
            'dataType' => 'NUMERIC',
            'configId' => 'config-1',
            'timestamp' => '2026-01-02T03:04:05Z',
            'metadata' => 'not a dict',
        ])
            ->and($sent[1]['sessionId'])->toBe('session-1')
            ->and($sent[1]['name'])->toBe('session-score')
            ->and($sent[1])->not->toHaveKey('traceId')
            ->and($sent[1]['timestamp'])->toEndWith('Z');
    });

    it('sends the exact JSON the Python SDK sends for the same scores', function (): void {
        $mock = scoreMock();
        $timestamp = CarbonImmutable::parse('2026-01-02 03:04:05', 'UTC');
        $cases = [
            ['name' => 'numeric', 'value' => 0.9, 'traceId' => TRACE_A, 'observationId' => OBSERVATION_B, 'dataType' => 'NUMERIC', 'comment' => 'fine'],
            ['name' => 'int-value', 'value' => 1, 'traceId' => TRACE_A],
            ['name' => 'boolean', 'value' => true, 'traceId' => TRACE_A, 'dataType' => ScoreDataType::Boolean],
            ['name' => 'categorical', 'value' => 'good', 'sessionId' => 'session-1', 'dataType' => ScoreDataType::Categorical, 'configId' => 'config-1'],
            ['name' => 'text', 'value' => 'free text', 'datasetRunId' => 'run-1', 'dataType' => 'TEXT', 'environment' => 'override'],
            ['name' => 'correction', 'value' => 'corrected output', 'traceId' => TRACE_A, 'observationId' => OBSERVATION_B, 'dataType' => ScoreDataType::Correction],
            ['name' => 'dict-metadata', 'value' => 0.5, 'traceId' => TRACE_A, 'metadata' => ['evaluator' => 'judge', 'nested' => ['steps' => [1, 2]]]],
            ['name' => 'list-metadata', 'value' => 0.5, 'traceId' => TRACE_A, 'metadata' => ['a', 1]],
        ];

        foreach ($cases as $i => $case) {
            Langfuse::createScore(...$case, scoreId: "score-{$i}", timestamp: $timestamp);
        }
        Langfuse::createScore(
            name: 'accuracy',
            value: 0.9,
            traceId: TRACE_A,
            observationId: OBSERVATION_B,
            scoreId: 'score-1',
            dataType: 'NUMERIC',
            comment: 'fine',
            configId: 'config-1',
            metadata: 'not a dict',
            timestamp: $timestamp,
        );
        Langfuse::flush();

        // Captured from langfuse==5.0.2 posting these same calls through a mock transport.
        $python = file_get_contents(__DIR__ . '/../Fixtures/python-5.0.2-create-score-body.json');

        $pending = $mock->getLastPendingRequest();
        expect((string) $pending?->body()?->all())->toBe($python);
    });

    it('sends a timestamp in another time zone with its offset, as Python sends an aware datetime', function (): void {
        $mock = scoreMock();

        Langfuse::createScore(name: 'zoned', value: 1.0, sessionId: 'session-1', timestamp: CarbonImmutable::parse('2026-01-02 03:04:05.250000', 'America/New_York'));
        Langfuse::flush();

        expect(sentScores($mock)[0]['timestamp'])->toBe('2026-01-02T03:04:05.250000-05:00');
    });

    it('defaults the id to a fresh observation-style id and the timestamp to now in UTC', function (): void {
        $mock = scoreMock();
        $this->travelTo(CarbonImmutable::parse('2026-03-04 05:06:07.123456', 'UTC'));

        Langfuse::createScore(name: 'defaults', value: 1, traceId: TRACE_A);
        Langfuse::flush();

        expect(sentScores($mock)[0]['id'])->toMatch('/^[0-9a-f]{16}$/')
            ->and(sentScores($mock)[0]['timestamp'])->toBe('2026-03-04T05:06:07.123456Z');
    });

    it('leaves the environment out when none is configured', function (): void {
        Config::set('langfuse.environment', null);
        $mock = scoreMock();

        Langfuse::createScore(name: 'no-env', value: 1, traceId: TRACE_A);
        Langfuse::flush();

        expect(sentScores($mock)[0])->not->toHaveKey('environment');
    });

    it('sends nothing while tracing is off or a key is missing', function (string $setting, mixed $value): void {
        Config::set($setting, $value);
        $mock = scoreMock();

        Langfuse::createScore(name: 'ignored', value: 1, traceId: TRACE_A);
        Langfuse::flush();

        $mock->assertNothingSent();
        expect(app(Tracer::class)->bufferedScoreCount())->toBe(0);
    })->with([
        'tracing disabled' => ['langfuse.tracing_enabled', false],
        'no public key' => ['langfuse.public_key', ''],
        'no secret key' => ['langfuse.secret_key', ''],
    ]);

    it('sends the comment and metadata as given, without the mask or content capture, as Python does', function (): void {
        Config::set('langfuse.capture_content', false);
        Langfuse::mask(fn (mixed $data): string => '[MASKED]');
        $mock = scoreMock();

        Langfuse::createScore(name: 'graded', value: 1, traceId: TRACE_A, comment: 'Synthetic comment', metadata: ['grader' => 'rubric-v1']);
        Langfuse::flush();

        expect(sentScores($mock)[0])->toMatchArray(['comment' => 'Synthetic comment', 'metadata' => ['grader' => 'rubric-v1']]);
    });

    it('serializes metadata the way the Python SDK serializes it', function (): void {
        $mock = scoreMock();

        Langfuse::createScore(name: 'serialized', value: 1, traceId: TRACE_A, metadata: [
            'at' => CarbonImmutable::parse('2026-01-02 03:04:05', 'UTC'),
            'kind' => ScoreDataType::Text,
            'empty' => [],
        ]);
        Langfuse::createScore(name: 'empty', value: 1, traceId: TRACE_A, metadata: []);
        Langfuse::flush();

        $pending = $mock->getLastPendingRequest();
        expect((string) $pending?->body()?->all())
            ->toContain('"metadata":{"at":"2026-01-02T03:04:05Z","kind":"TEXT","empty":[]}')
            ->toContain('"name":"empty","value":1.0,"environment":"staging","timestamp":')
            ->toEndWith(',"metadata":{}}]');
    });

    it('logs an error instead of raising when the score cannot be built', function (): void {
        Log::spy();
        $tracer = app(Tracer::class);
        Date::useCallable(static fn (): never => throw new \RuntimeException('clock failed'));

        Langfuse::createScore(name: 'invalid', value: 1.0, traceId: TRACE_A);

        Date::useDefault();
        expect($tracer->bufferedScoreCount())->toBe(0);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_starts_with($message, 'Error creating score: Failed to process score event for trace_id=' . TRACE_A . ', name=invalid.'))->once();
    });
});

describe('sampling', function (): void {
    it('follows the trace sampling, keeping session and dataset run scores', function (): void {
        Config::set('langfuse.sample_rate', 0.5);
        $mock = scoreMock();

        // The sampler keeps a trace when its low 64 bits fall below rate * 2^64.
        Langfuse::createScore(name: 'sampled', value: 1.0, traceId: str_repeat('0', 32));
        Langfuse::createScore(name: 'dropped', value: 1.0, traceId: str_repeat('f', 32));
        Langfuse::createScore(name: 'session', value: 1.0, sessionId: 'session-1');
        Langfuse::createScore(name: 'dataset-run', value: 1.0, datasetRunId: 'run-1');
        Langfuse::flush();

        expect(array_column(sentScores($mock), 'name'))->toBe(['sampled', 'session', 'dataset-run']);
    });

    it('drops scores for sampled-out traces, from an observation too', function (): void {
        Config::set('langfuse.sample_rate', 0.0);
        $mock = scoreMock();

        Langfuse::createScore(name: 'dropped', value: 1.0, traceId: str_repeat('0', 32));
        Langfuse::startAsCurrentObservation('span', function (Observation $span): void {
            $span->score(name: 'dropped-span', value: 1.0);
            $span->scoreTrace(name: 'dropped-trace', value: 1.0);
        });
        Langfuse::flush();

        $mock->assertNothingSent();
    });

    it('keeps a score whose trace id is not 32 hex characters, which no sampler can judge', function (): void {
        Config::set('langfuse.sample_rate', 0.0);
        $mock = scoreMock();

        Langfuse::createScore(name: 'legacy', value: 1.0, traceId: 'legacy-trace-id');
        Langfuse::flush();

        expect(array_column(sentScores($mock), 'name'))->toBe(['legacy']);
    });
});

describe('scoring from an observation', function (): void {
    it('scores the observation, or its whole trace', function (): void {
        $mock = scoreMock();

        $span = Langfuse::startObservation('graded');
        $span->score(name: 'accuracy', value: 0.95, dataType: 'NUMERIC', comment: 'High accuracy result');
        $span->scoreTrace(name: 'overall', value: 0.9);
        $span->end();
        Langfuse::flush();

        [$observationScore, $traceScore] = sentScores($mock);
        expect($observationScore)->toMatchArray(['traceId' => $span->traceId, 'observationId' => $span->id, 'name' => 'accuracy', 'comment' => 'High accuracy result'])
            ->and($traceScore)->toMatchArray(['traceId' => $span->traceId, 'name' => 'overall'])
            ->and($traceScore)->not->toHaveKey('observationId');
    });

    it('uses the propagated environment for span.score', function (): void {
        $mock = scoreMock();
        Config::set('langfuse.environment', 'proxy-prod');

        Langfuse::propagateAttributes(function (): void {
            Langfuse::startAsCurrentObservation('request-span', function (Observation $span): void {
                $span->score(name: 'quality', value: 1.0, dataType: 'NUMERIC');
            });
        }, environment: 'dev');
        Langfuse::flush();

        expect(sentScores($mock))->toHaveCount(1)
            ->and(sentScores($mock)[0]['environment'])->toBe('dev');
    });

    it('uses the propagated environment for span.scoreTrace', function (): void {
        $mock = scoreMock();
        Config::set('langfuse.environment', 'proxy-prod');

        Langfuse::propagateAttributes(function (): void {
            Langfuse::startAsCurrentObservation('request-span', function (Observation $span): void {
                $span->scoreTrace(name: 'overall-quality', value: 0.95);
            });
        }, environment: 'staging');
        Langfuse::flush();

        expect(sentScores($mock))->toHaveCount(1)
            ->and(sentScores($mock)[0]['environment'])->toBe('staging');
    });

    it('uses the propagated environment for the current-span and current-trace helpers', function (): void {
        $mock = scoreMock();
        Config::set('langfuse.environment', 'proxy-prod');

        Langfuse::propagateAttributes(function (): void {
            Langfuse::startAsCurrentObservation('request-span', function (): void {
                Langfuse::scoreCurrentSpan(name: 'span-quality', value: 0.9, dataType: 'NUMERIC');
                Langfuse::scoreCurrentTrace(name: 'trace-quality', value: 0.8, dataType: 'NUMERIC');
            });
        }, environment: 'qa');
        Langfuse::flush();

        expect(array_column(sentScores($mock), 'environment'))->toBe(['qa', 'qa'])
            ->and(sentScores($mock)[0])->toHaveKey('observationId')
            ->and(sentScores($mock)[1])->not->toHaveKey('observationId');
    });

    it('does nothing from the current-span helpers when nothing is current', function (): void {
        $mock = scoreMock();

        Langfuse::scoreCurrentSpan(name: 'orphan', value: 1);
        Langfuse::scoreCurrentTrace(name: 'orphan', value: 1);
        Langfuse::flush();

        $mock->assertNothingSent();
    });
});

describe('the fake', function (): void {
    it('records scores and asserts on them', function (): void {
        $fake = Langfuse::fake();

        Langfuse::observe('reply', function (Observation $reply): void {
            $reply->score(name: 'helpfulness', value: 0.75, comment: 'Synthetic comment');
            $reply->scoreTrace(name: 'resolved', value: true, dataType: ScoreDataType::Boolean);
        });
        Langfuse::createScore(name: 'session-rating', value: 'good', sessionId: 'session-1');

        $fake->assertScored('helpfulness')
            ->assertScored('helpfulness', fn (RecordedScore $score): bool => $score->value === 0.75 && $score->observationId !== null)
            ->assertScored('resolved', fn (RecordedScore $score): bool => $score->value === 1.0 && $score->dataType === 'BOOLEAN', times: 1)
            ->assertScored('session-rating', fn (RecordedScore $score): bool => $score->subject() === ['kind' => 'session', 'id' => 'session-1'])
            ->assertNotScored('accuracy');

        expect($fake->scores())->toHaveCount(3);
    });

    it('records nothing for a sampled-out trace, as production would send nothing', function (): void {
        Config::set('langfuse.sample_rate', 0.0);
        $fake = Langfuse::fake();

        Langfuse::observe('reply', fn (Observation $reply) => $reply->score(name: 'dropped', value: 1));

        $fake->assertNothingScored();
    });

    it('fails with the recorded scores listed', function (): void {
        $fake = Langfuse::fake();
        Langfuse::createScore(name: 'helpfulness', value: 0.5, traceId: TRACE_A);

        expect(fn () => $fake->assertScored('accuracy'))->toThrow(AssertionFailedError::class, 'helpfulness = 0.5 (trace ' . TRACE_A . ')')
            ->and(fn () => $fake->assertNothingScored())->toThrow(AssertionFailedError::class, 'Expected nothing scored, but 1 score(s) were recorded.')
            ->and(fn () => $fake->assertScored('helpfulness', times: 2))->toThrow(AssertionFailedError::class);
    });

    it('keeps scores off the network', function (): void {
        $mock = scoreMock();
        LangfuseFake::install();

        Langfuse::createScore(name: 'local-only', value: 1, traceId: TRACE_A);
        Langfuse::flush();

        $mock->assertNothingSent();
    });
});
