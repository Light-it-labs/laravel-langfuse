<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\QueueExporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Jobs\ExportTracesJob;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;
use Lightit\Langfuse\Tests\Support\LeavesObservationOpenJob;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.host', 'http://langfuse.test');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

function inMemoryExporter(): InMemoryExporter
{
    $exporter = new InMemoryExporter();
    app()->instance(Exporter::class, $exporter);

    return $exporter;
}

/**
 * Runs a job through the real queue worker, as `queue:work` would on a non-sync connection.
 */
function workJob(LeavesObservationOpenJob $job): void
{
    Config::set('queue.failed.driver', 'null');

    $payload = json_encode([
        'uuid' => (string) Str::uuid(),
        'displayName' => $job::class,
        'job' => 'Illuminate\Queue\CallQueuedHandler@call',
        'maxTries' => 1,
        'maxExceptions' => null,
        'failOnTimeout' => false,
        'backoff' => null,
        'timeout' => null,
        'data' => ['commandName' => $job::class, 'command' => serialize($job)],
    ], JSON_THROW_ON_ERROR);

    try {
        app('queue.worker')->process('redis', new SyncJob(app(), $payload, 'redis', 'default'), new WorkerOptions(maxTries: 1));
    } catch (RuntimeException) {
        // The worker rethrows after reporting; the failure itself is what the test exercises.
    }
}

describe('draining mid-run', function (): void {
    it('flushes inline once flush_at observations have ended', function (): void {
        Config::set('langfuse.flush_at', 3);
        $exporter = inMemoryExporter();
        $tracer = app(Tracer::class);

        $tracer->startObservation('one')->end();
        $tracer->startObservation('two')->end();

        expect($exporter->batches)->toBe([])->and($tracer->bufferedCount())->toBe(2);

        $tracer->startObservation('three')->end();

        expect($exporter->batches)->toHaveCount(1)
            ->and(array_column($exporter->spans(), 'name'))->toBe(['one', 'two', 'three'])
            ->and($tracer->bufferedCount())->toBe(0);
    });

    it('flushes inline when an observation ends more than flush_interval seconds after the last export', function (): void {
        Config::set('langfuse.flush_interval', 5);
        $exporter = inMemoryExporter();
        $tracer = app(Tracer::class);

        $tracer->startObservation('early')->end();
        $this->travel(4)->seconds();
        $tracer->startObservation('within')->end();

        expect($exporter->batches)->toBe([]);

        $this->travel(2)->seconds();
        $tracer->startObservation('late')->end();

        expect(array_column($exporter->spans(), 'name'))->toBe(['early', 'within', 'late']);

        $tracer->startObservation('after')->end();

        expect($exporter->batches)->toHaveCount(1)->and($tracer->bufferedCount())->toBe(1);
    });

    it('caps the buffer at 2048, dropping the oldest with one warning', function (): void {
        Config::set('langfuse.flush_at', 10_000);
        Log::spy();
        $exporter = inMemoryExporter();
        $tracer = app(Tracer::class);

        for ($i = 0; $i < Tracer::MAX_QUEUE_SIZE + 2; $i++) {
            $tracer->startObservation("observation-{$i}")->end();
        }

        expect($tracer->bufferedCount())->toBe(2048);

        $tracer->flush();
        $names = array_column($exporter->spans(), 'name');

        expect($names[0])->toBe('observation-2')->and(end($names))->toBe('observation-2049');
        Log::shouldHaveReceived('warning')
            ->with('The Langfuse export buffer is full; dropping the oldest observations.')
            ->once();
    });
});

describe('the safety net at the end of a unit of work', function (): void {
    it('ends what an HTTP request left open with a warning, then exports it', function (): void {
        $exporter = inMemoryExporter();
        Route::get('/leaves-open', function (Tracer $tracer): string {
            $tracer->startObservation('request-work');
            $tracer->startObservation('finished')->end();

            return 'ok';
        });

        $this->get('/leaves-open')->assertOk();

        $span = $exporter->span('request-work');
        expect($span['attributes']['langfuse.observation.level'])->toBe('WARNING')
            ->and($span['status']['message'] ?? $span['attributes']['langfuse.observation.status_message'])
            ->toBe(WorkLifecycle::UNENDED_MESSAGE)
            ->and($exporter->span('finished')['attributes'])->not->toHaveKey('langfuse.observation.level');
    });

    it('ends what a queue job left open when it is processed', function (): void {
        $exporter = inMemoryExporter();

        workJob(new LeavesObservationOpenJob());

        expect($exporter->span('job-work')['attributes']['langfuse.observation.level'])->toBe('WARNING');
    });

    it('ends what a failed queue job left open', function (): void {
        $exporter = inMemoryExporter();

        workJob(new LeavesObservationOpenJob(fails: true));

        expect($exporter->span('job-work')['attributes']['langfuse.observation.level'])->toBe('WARNING')
            ->and($exporter->batches)->toHaveCount(1);
    });

    it('leaves a sync job to the unit of work that dispatched it', function (): void {
        $exporter = inMemoryExporter();
        $tracer = app(Tracer::class);
        $outer = $tracer->startObservation('outer-request');

        dispatch_sync(new LeavesObservationOpenJob());

        expect($exporter->batches)->toBe([])->and($outer->isEnded())->toBeFalse();
    });

    it('ends what an Artisan command left open when it terminates', function (): void {
        $exporter = inMemoryExporter();
        Artisan::command('langfuse-test:leaves-open', function (Tracer $tracer): void {
            $tracer->startObservation('command-work');
        });

        Artisan::call('langfuse-test:leaves-open');

        expect($exporter->batches)->toBe([]);

        // What `artisan` does once the command returns.
        app()->terminate();

        expect($exporter->span('command-work')['attributes']['langfuse.observation.level'])->toBe('WARNING');
    });

    it('keeps an ERROR recorded before the work ended', function (): void {
        $exporter = inMemoryExporter();
        app(Tracer::class)->startObservation('failed-work')->fail('Synthetic provider error.');

        WorkLifecycle::finish(app());

        expect($exporter->span('failed-work')['attributes']['langfuse.observation.level'])->toBe('ERROR');
    });

    it('does nothing when no tracer was used', function (): void {
        WorkLifecycle::finish(app());

        expect(app()->resolved(Tracer::class))->toBeFalse();
    });
});

describe('transports', function (): void {
    it('exports over HTTP from this process by default, once the request has finished', function (): void {
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);
        Route::get('/traced', function (Tracer $tracer) use ($mock): string {
            $tracer->startObservation('deferred-work')->end();

            return $mock->getRecordedResponses() === [] ? 'not yet sent' : 'sent too early';
        });

        expect(app(Exporter::class))->toBeInstanceOf(HttpExporter::class);

        $this->get('/traced')->assertSeeText('not yet sent');

        $mock->assertSentCount(1);
    });

    it('hands batches to ExportTracesJob on langfuse.queue in queue mode', function (): void {
        Config::set('langfuse.export', 'queue');
        Config::set('langfuse.queue', 'telemetry');
        Queue::fake();

        expect(app(Exporter::class))->toBeInstanceOf(QueueExporter::class);

        $tracer = app(Tracer::class);
        $tracer->startObservation('queued-work')->end();
        $tracer->flush();

        Queue::assertPushedOn('telemetry', ExportTracesJob::class, function (ExportTracesJob $job): bool {
            return $job->payload['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['name'] === 'queued-work';
        });
    });

    it('exports inline when queue mode runs on the sync connection', function (): void {
        Config::set('langfuse.export', 'queue');
        Config::set('queue.default', 'sync');
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        $tracer = app(Tracer::class);
        $tracer->startObservation('sync-queued-work')->end();
        $tracer->flush();

        $mock->assertSentCount(1);
    });
});

describe('finished work held open', function (): void {
    it('ends it at the time it finished, without the unended warning', function (): void {
        $exporter = inMemoryExporter();
        $tracer = app(Tracer::class);
        $generation = $tracer->startObservation('step 0');
        $finished = \Lightit\Langfuse\Otel\OtelTimestamp::now();
        $generation->finishedAt($finished);
        usleep(5000);

        WorkLifecycle::finish(app());

        $span = $exporter->span('step 0');

        expect($span['endTimeUnixNano'])->toBe($finished->toNanoString())
            ->and($span['attributes'])->not->toHaveKey('langfuse.observation.level');
    });
});
