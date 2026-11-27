<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Lightit\Langfuse\Export\ExportPause;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\QueueExporter;
use Lightit\Langfuse\Export\ScoreBatches;
use Lightit\Langfuse\Export\ScoreExporter;
use Lightit\Langfuse\Jobs\ExportScoresJob;
use Lightit\Langfuse\Requests\CreateScoresRequest;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\Tracer;
use Mockery;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

/**
 * Ports of the Python SDK 5.0.2's `tests/unit/test_score_consumer.py` delivery cases, plus how
 * scores ride the package's export lifecycle. The thread-only cases (pausing a consumer that holds
 * a carried-over score, waking a blocked thread, re-forking) have no PHP analogue.
 */

final class RecordingExporter implements Exporter, ScoreExporter
{
    /** @var list<array<string, mixed>> */
    public array $scores = [];

    public function export(array $spans): void
    {
    }

    public function exportScores(array $scores): void
    {
        $this->scores = [...$this->scores, ...$scores];
    }
}

/**
 * @return array<string, mixed>
 */
function queuedScore(string $name, array $fields = []): array
{
    return ['id' => "id-{$name}", 'traceId' => str_repeat('a', 32), 'name' => $name, 'value' => 1.0, ...$fields];
}

/**
 * @return list<array<string, mixed>>
 */
function sentScoreList(Response $response): array
{
    $pending = $response->getPendingRequest();
    assert($pending instanceof PendingRequest);

    return json_decode((string) $pending->body()?->all(), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return list<list<string>>
 */
function sentScoreNames(MockClient $mock): array
{
    return array_map(
        static fn (Response $response): array => array_column(sentScoreList($response), 'name'),
        $mock->getRecordedResponses(),
    );
}

function accepted(): MockResponse
{
    return MockResponse::make(['message' => 'Accepted'], 202);
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'http://langfuse.test');
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

describe('the score consumer', function (): void {
    it('sends queued scores as one list', function (): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);

        app(HttpExporter::class)->exportScores([queuedScore('a'), queuedScore('b'), queuedScore('c')]);

        $mock->assertSentCount(1);
        $pending = $mock->getLastPendingRequest();
        expect($pending?->getUrl())->toBe('http://langfuse.test/api/public/scores')
            ->and($pending?->headers()->get('Content-Type'))->toBe('application/json')
            ->and(sentScoreNames($mock))->toBe([['a', 'b', 'c']]);
        Log::shouldNotHaveReceived('error');
    });

    it('splits batches at fifteen scores, as the consumer does by default', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        $scores = array_map(fn (int $i): array => queuedScore("s{$i}"), range(1, 16));

        app(HttpExporter::class)->exportScores($scores);

        expect(array_map(count(...), sentScoreNames($mock)))->toBe([15, 1]);
    });

    it('splits batches at flush_at', function (): void {
        expect(ScoreBatches::batches([queuedScore('a'), queuedScore('b'), queuedScore('c')], maxScores: 2))
            ->sequence(
                fn ($batch) => $batch->toHaveCount(2),
                fn ($batch) => $batch->toHaveCount(1),
            );
    });

    it('splits batches at the byte limit without reordering', function (): void {
        $scores = array_map(fn (string $name): array => queuedScore($name, ['comment' => str_repeat('x', 100)]), ['a', 'b', 'c']);
        $itemSize = strlen(CreateScoresRequest::encode($scores[0]));
        $limit = 2 * $itemSize + 3;

        $batches = ScoreBatches::batches($scores, maxBytes: $limit);

        expect(array_map(fn (array $batch): array => array_column($batch, 'name'), $batches))->toBe([['a', 'b'], ['c']]);

        foreach ($batches as $batch) {
            expect(strlen(CreateScoresRequest::encode($batch)))->toBeLessThanOrEqual($limit);
        }
    });

    it('drops a score larger than the byte limit, logging its name only', function (): void {
        Log::spy();

        $batches = ScoreBatches::batches([queuedScore('huge', ['comment' => str_repeat('x', 500)]), queuedScore('small')], maxBytes: 200);

        expect(array_map(fn (array $batch): array => array_column($batch, 'name'), $batches))->toBe([['small']]);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Score name=huge')
            && ! str_contains($message, 'xxx'))->once();
    });

    it('logs a partial success by its counts, without the server messages, and does not retry it', function (): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make([
            'accepted' => 1,
            'rejected' => 1,
            'errors' => [['message' => 'b: value must be numeric']],
        ], 207)]);

        app(HttpExporter::class)->exportScores([queuedScore('a'), queuedScore('b', ['value' => 'not-a-number'])]);

        $mock->assertSentCount(1);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'accepted 1 and rejected 1 of 2 scores')
            && ! str_contains($message, 'value must be numeric'))->once();
        expect(app(ExportPause::class)->isPaused())->toBeFalse();
    });

    it('accepts a single-score response', function (): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make(['id' => 'id-a'], 200)]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        $mock->assertSentCount(1);
        Log::shouldNotHaveReceived('error');
    });

    it('retries a transient failure', function (int|string $failure): void {
        Log::spy();
        $bodies = [];
        MockClient::global([CreateScoresRequest::class => function (PendingRequest $pending) use (&$bodies, $failure): MockResponse {
            $bodies[] = (string) $pending->body()?->all();

            if (count($bodies) > 1) {
                return accepted();
            }

            if (is_int($failure)) {
                return MockResponse::make(['message' => 'transient'], $failure);
            }

            throw new FatalRequestException(new \RuntimeException($failure), $pending);
        }]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        expect($bodies)->toHaveCount(2)
            ->and($bodies[0])->toBe($bodies[1]);
        Log::shouldNotHaveReceived('error');
    })->with([
        'server error' => [500],
        'rate limited' => [429],
        'connect error' => ['connection refused'],
        'timeout' => ['timed out'],
    ]);

    it('waits 2^n seconds with full jitter between tries, as backoff.expo does', function (): void {
        MockClient::global([CreateScoresRequest::class => MockResponse::make([], 503)]);
        Config::set('langfuse.timeout', 30);
        mt_srand(7);
        $first = mt_rand() / mt_getrandmax();
        $second = mt_rand() / mt_getrandmax();
        mt_srand(7);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        Sleep::assertSequence([
            Sleep::usleep((int) round($first * 1 * 1_000_000)),
            Sleep::usleep((int) round($second * 2 * 1_000_000)),
        ]);
    });

    it('gives up after three tries, without pausing span exports', function (): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make(['message' => 'unavailable'], 503)]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        $mock->assertSentCount(3);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Failed to send 1 scores')
            && str_contains($message, 'Service Unavailable'))->once();
        expect(app(ExportPause::class)->isPaused())->toBeFalse();
    });

    it('stops a flush at the first batch Langfuse cannot take, so an outage costs one timeout', function (): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make([], 503)]);
        $scores = array_map(fn (int $i): array => queuedScore("s{$i}"), range(1, 31));

        app(HttpExporter::class)->exportScores($scores);

        $mock->assertSentCount(3);
        expect(array_unique(array_map(count(...), sentScoreNames($mock))))->toBe([15]);
        Log::shouldHaveReceived('error')->with('API error: Langfuse could not be reached; 16 more scores from this flush will be dropped.')->once();
    });

    it('reports an unexpected failure as worth another attempt, never throwing', function (): void {
        Log::spy();
        MockClient::global([CreateScoresRequest::class => function (): never {
            throw new \LogicException('Unexpected.');
        }]);

        expect(app(HttpExporter::class)->sendScores([queuedScore('a')]))->toBeFalse();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Unexpected.'))->once();
    });

    it('does not retry a client error', function (int $status): void {
        Log::spy();
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make(['message' => 'nope'], $status)]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        $mock->assertSentCount(1);
        Log::shouldHaveReceived('error')->once();
        expect(app(ExportPause::class)->isPaused())->toBeFalse();
    })->with([400, 401, 403, 404]);

    it('stops retrying once the next wait would pass langfuse.timeout', function (): void {
        Config::set('langfuse.timeout', 0.5);
        $attempts = 0;
        MockClient::global([CreateScoresRequest::class => function (PendingRequest $pending) use (&$attempts): never {
            $attempts++;
            Sleep::for(500)->milliseconds();

            throw new FatalRequestException(new \RuntimeException('timed out'), $pending);
        }]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        expect($attempts)->toBe(1);
    });

    it('still sends scores while span exports are paused', function (): void {
        app(ExportPause::class)->pause();
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        $mock->assertSentCount(1);
    });

    it('never throws, even when the response cannot be read', function (): void {
        Log::spy();
        MockClient::global([CreateScoresRequest::class => MockResponse::make('not json', 207)]);

        app(HttpExporter::class)->exportScores([queuedScore('a')]);

        Log::shouldHaveReceived('error')->once();
    });
});

describe('the export lifecycle', function (): void {
    it('sends scores after the response, not while the request runs', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        Route::get('/feedback', function (Tracer $tracer) use ($mock): string {
            $tracer->score(name: 'helpful', value: 1, traceId: str_repeat('a', 32));

            return $mock->getRecordedResponses() === [] ? 'not yet sent' : 'sent too early';
        });

        $this->get('/feedback')->assertSeeText('not yet sent');

        $mock->assertSentCount(1);
        expect(sentScoreNames($mock))->toBe([['helpful']]);
    });

    it('flushes scores when no observation was recorded', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        $tracer = app(Tracer::class);

        $tracer->score(name: 'session-feedback', value: 'good', sessionId: 'session-1');
        $tracer->flush();

        $mock->assertSentCount(1);
    });

    it('does not send scores mid-request when spans drain on the flush interval', function (): void {
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200), CreateScoresRequest::class => accepted()]);
        $tracer = app(Tracer::class);

        $tracer->score(name: 'early', value: 1, traceId: str_repeat('a', 32));
        $this->travel(10)->seconds();
        $tracer->startObservation('late-span')->end();

        expect(array_map(fn (Response $response): string => $response->getRequest()::class, $mock->getRecordedResponses()))
            ->toBe([ExportTracesRequest::class])
            ->and($tracer->bufferedScoreCount())->toBe(1);
    });

    it('swallows a score exporter that throws', function (): void {
        Log::spy();
        app()->instance(ScoreExporter::class, new class implements ScoreExporter {
            public function exportScores(array $scores): void
            {
                throw new \RuntimeException('The score exporter blew up.');
            }
        });
        app()->forgetInstance(Tracer::class);
        $tracer = app(Tracer::class);

        $tracer->score(name: 'unsent', value: 1, sessionId: 'session-1');
        $tracer->flush();

        Log::shouldHaveReceived('warning')->with('Langfuse tracing failed.', ['reason' => 'The score exporter blew up.'])->once();
    });

    it('sends scores to an app exporter bound in place of the package one when it takes scores', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        $recorder = new RecordingExporter();
        app()->instance(Exporter::class, $recorder);
        app()->forgetInstance(Tracer::class);

        $tracer = app(Tracer::class);
        $tracer->score(name: 'routed', value: 1, sessionId: 'session-1');
        $tracer->flush();

        expect(array_column($recorder->scores, 'name'))->toBe(['routed']);
        $mock->assertNothingSent();
    });

    it('falls back to the configured transport when the app exporter takes only spans', function (): void {
        app()->instance(Exporter::class, new InMemoryExporter());

        expect(app(ScoreExporter::class))->toBeInstanceOf(HttpExporter::class);
    });

    it('lets a tracer built by hand send scores through its exporter', function (): void {
        $recorder = new RecordingExporter();
        $tracer = new Tracer($recorder, new Masker());

        $tracer->score(name: 'by-hand', value: 1, sessionId: 'session-1');
        $tracer->flush();

        expect(array_column($recorder->scores, 'name'))->toBe(['by-hand']);
    });

    it('drains inline once flush_at scores are buffered', function (): void {
        Config::set('langfuse.flush_at', 2);
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        $tracer = app(Tracer::class);

        $tracer->score(name: 'first', value: 1, sessionId: 'session-1');
        $mock->assertNothingSent();
        $tracer->score(name: 'second', value: 1, sessionId: 'session-1');

        $mock->assertSentCount(1);
        expect($tracer->bufferedScoreCount())->toBe(0);
    });
});

describe('queue mode', function (): void {
    beforeEach(function (): void {
        Config::set('langfuse.export', 'queue');
        Config::set('langfuse.queue', 'telemetry');
        // ExportScoresJob is encrypted, which needs the app key every Laravel app has.
        Config::set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    });

    it('hands each batch of scores to ExportScoresJob on langfuse.queue', function (): void {
        Queue::fake();

        expect(app(ScoreExporter::class))->toBeInstanceOf(QueueExporter::class);

        $tracer = app(Tracer::class);
        $tracer->score(name: 'queued', value: 0.5, traceId: str_repeat('a', 32));
        $tracer->flush();

        Queue::assertPushedOn('telemetry', ExportScoresJob::class, fn (ExportScoresJob $job): bool => $job->scores[0]['name'] === 'queued');
    });

    it('sends inline on the sync connection', function (): void {
        Config::set('queue.default', 'sync');
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);

        $tracer = app(Tracer::class);
        $tracer->score(name: 'sync-queued', value: 0.5, sessionId: 'session-1');
        $tracer->flush();

        $mock->assertSentCount(1);
    });

    it('releases a batch Langfuse could not take, to try again later', function (): void {
        MockClient::global([CreateScoresRequest::class => MockResponse::make([], 503)]);
        $job = new ExportScoresJob([queuedScore('a')]);
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once()->with(ExportScoresJob::RELEASE_DELAYS[0]);
        $queueJob->shouldReceive('isReleased', 'isDeleted', 'hasFailed')->andReturn(false);
        $job->setJob($queueJob);

        app()->call([$job, 'handle']);
    });

    it('sends even while span exports are paused', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => MockResponse::make(['message' => 'Accepted'], 202)]);
        app(ExportPause::class)->pause();
        $job = new ExportScoresJob([queuedScore('a')]);
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');
        $job->setJob($queueJob);

        app()->call([$job, 'handle']);

        $mock->assertSentCount(1);
    });

    it('releases a batch that failed unexpectedly instead of dropping it', function (): void {
        MockClient::global([CreateScoresRequest::class => function (): never {
            throw new \LogicException('Unexpected.');
        }]);
        $job = new ExportScoresJob([queuedScore('a')]);
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once()->with(ExportScoresJob::RELEASE_DELAYS[0]);
        $job->setJob($queueJob);

        app()->call([$job, 'handle']);
    });

    it('is encrypted on the queue, since comments and metadata are sent unmasked', function (): void {
        expect(new ExportScoresJob([]))->toBeInstanceOf(ShouldBeEncrypted::class);
    });

    it('drops the batch with an error once its attempts run out, without failing the job', function (): void {
        Log::spy();
        MockClient::global([CreateScoresRequest::class => MockResponse::make([], 503)]);
        $job = new ExportScoresJob([queuedScore('a')]);
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(5);
        $queueJob->shouldNotReceive('release');
        $job->setJob($queueJob);

        app()->call([$job, 'handle']);

        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'after 5 attempt(s)'))->once();
    });

    it('tries a sync job even while exports are paused, as there is no later attempt', function (): void {
        $mock = MockClient::global([CreateScoresRequest::class => accepted()]);
        app(ExportPause::class)->pause();
        $job = new ExportScoresJob([queuedScore('a')]);
        $job->setJob(new SyncJob(app(), json_encode(['uuid' => (string) Str::uuid(), 'job' => 'x', 'data' => []]), 'sync', 'telemetry'));

        app()->call([$job, 'handle']);

        $mock->assertSentCount(1);
    });
});
