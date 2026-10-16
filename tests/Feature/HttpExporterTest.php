<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\Export\ExportPause;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\OtlpBatches;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

function exportedSpan(string $name = 'SupportAgent', string $spanId = '00f067aa0ba902b7', array $attributes = []): OtelSpan
{
    return new OtelSpan(
        traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
        spanId: $spanId,
        parentSpanId: null,
        name: $name,
        startTimeUnixNano: '1789689600000000000',
        endTimeUnixNano: '1789689601500000000',
        attributes: $attributes,
    );
}

function sentPending(Response $response): PendingRequest
{
    $pending = $response->getPendingRequest();
    assert($pending instanceof PendingRequest);

    return $pending;
}

/**
 * @return array<string, mixed>
 */
function sentBody(Response $response): array
{
    $json = gzdecode((string) sentPending($response)->body()?->all());
    assert(is_string($json));

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return list<string>
 */
function sentSpanNames(Response $response): array
{
    return array_column(sentBody($response)['resourceSpans'][0]['scopeSpans'][0]['spans'], 'name');
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'http://langfuse.test');
    Config::set('app.name', 'pilot');
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('posts the batch to the OTLP endpoint with the ingestion and SDK headers', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
        $pending = sentPending($response);
        $headers = $pending->headers()->all();
        $body = sentBody($response);

        return $pending->getUrl() === 'http://langfuse.test/api/public/otel/v1/traces'
            && $headers['x-langfuse-ingestion-version'] === '4'
            && $headers['x-langfuse-sdk-name'] === OtelTracePayload::SDK_NAME
            && $body['resourceSpans'][0]['scopeSpans'][0]['scope']['name'] === OtelTracePayload::SCOPE_NAME;
    });
});

it('gzips the JSON body, as the Python SDK does by default', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
        $headers = sentPending($response)->headers()->all();
        $raw = (string) sentPending($response)->body()?->all();

        return $headers['Content-Encoding'] === 'gzip'
            && $headers['Content-Type'] === 'application/json'
            && str_starts_with($raw, "\x1f\x8b")
            && sentSpanNames($response) === ['SupportAgent'];
    });
});

it('times out after langfuse.timeout seconds', function (): void {
    Config::set('langfuse.timeout', 2);
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
        $config = sentPending($response)->config()->all();

        return $config['timeout'] === 2.0 && $config['connect_timeout'] === 2.0;
    });
});

it('sends nothing for an empty batch', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([]);

    $mock->assertNothingSent();
});

it('retries a transient failure as OpenTelemetry does, within langfuse.timeout in all', function (): void {
    Log::spy();
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 503)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    // 1 s and 2 s waits fit the default 5 s; the ~4 s one would pass the deadline.
    $mock->assertSentCount(3);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_starts_with($message, 'Transient error Service Unavailable encountered while exporting span batch, retrying in '))->twice();
    Log::shouldHaveReceived('error')->with('Failed to export span batch due to timeout, max retries or shutdown.')->once();
});

it('gives each retry only what is left of the deadline', function (): void {
    $mock = MockClient::global([MockResponse::make([], 503), MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $timeouts = array_map(fn (Response $response): float => sentPending($response)->config()->get('timeout'), $mock->getRecordedResponses());

    expect($timeouts[0])->toBe(5.0)
        ->and($timeouts[1])->toBeLessThan(4.2)->toBeGreaterThan(3.8);
});

it('waits what Retry-After asks when that fits the deadline', function (): void {
    $mock = MockClient::global([MockResponse::make([], 429, ['Retry-After' => '3']), MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSentCount(2);
    Sleep::assertSequence([Sleep::for(3)->seconds()]);
});

it('does not retry a status OpenTelemetry treats as final', function (): void {
    Log::spy();
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 500)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSentCount(1);
    Log::shouldHaveReceived('error')->with('Failed to export span batch code: 500, reason: Internal Server Error')->once();
});

it('retries and then swallows a connection failure', function (): void {
    Log::spy();
    $attempts = 0;
    MockClient::global([ExportTracesRequest::class => function (PendingRequest $pending) use (&$attempts): never {
        $attempts++;

        throw new \Saloon\Exceptions\Request\FatalRequestException(new \RuntimeException('refused'), $pending);
    }]);

    app(HttpExporter::class)->export([exportedSpan()]);

    expect($attempts)->toBe(3);
    Log::shouldHaveReceived('error')->with('Failed to export span batch due to timeout, max retries or shutdown.')->once();
});

describe('batch splitting', function (): void {
    it('splits spans across requests so none exceeds the cap', function (): void {
        $spans = [
            exportedSpan('first', '00f067aa0ba90201'),
            exportedSpan('second', '00f067aa0ba90202'),
            exportedSpan('third', '00f067aa0ba90203'),
        ];
        $twoSpans = strlen(json_encode(OtelTracePayload::wrap(array_slice($spans, 0, 2), 'pilot'), JSON_THROW_ON_ERROR));
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class), maxRequestBytes: $twoSpans)->export($spans);

        $mock->assertSentCount(2);
        expect(array_map(sentSpanNames(...), $mock->getRecordedResponses()))->toBe([['first', 'second'], ['third']]);

        foreach ($mock->getRecordedResponses() as $response) {
            expect(strlen((string) gzdecode((string) sentPending($response)->body()?->all())))->toBeLessThanOrEqual($twoSpans);
        }
    });

    it('drops a single span that can never fit, warning without its payload', function (): void {
        Log::spy();
        $secret = str_repeat('synthetic-content ', 200);
        $spans = [
            exportedSpan('small', '00f067aa0ba90201'),
            exportedSpan('huge', '00f067aa0ba90202', ['langfuse.observation.input' => $secret]),
        ];
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class), maxRequestBytes: 2000)->export($spans);

        $mock->assertSentCount(1);
        expect(sentSpanNames($mock->getLastResponse()))->toBe(['small']);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'Dropped a Langfuse span larger than the export request cap.'
                && $context['limit'] === 2000
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'synthetic-content'))
            ->once();
    });

    it('caps requests at 64 MiB by default', function (): void {
        expect(OtlpBatches::MAX_REQUEST_BYTES)->toBe(67_108_864);
    });

    it('still sends the next batch when Langfuse rejects one batch as malformed', function (): void {
        Log::spy();
        $spans = [exportedSpan('one', '00f067aa0ba90201'), exportedSpan('two', '00f067aa0ba90202')];
        $oneSpan = strlen(json_encode(OtelTracePayload::wrap([$spans[0]], 'pilot'), JSON_THROW_ON_ERROR));
        $mock = MockClient::global([MockResponse::make([], 400), MockResponse::make([], 200)]);

        new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class), maxRequestBytes: $oneSpan)->export($spans);

        $mock->assertSentCount(2);
        expect(sentSpanNames($mock->getLastResponse()))->toBe(['two']);
        Log::shouldHaveReceived('error')->with('Failed to export span batch code: 400, reason: Bad Request')->once();
    });

    it('pauses exports after Langfuse fails, so an outage costs one timeout rather than one per request', function (): void {
        Log::spy();
        $spans = [exportedSpan('one', '00f067aa0ba90201'), exportedSpan('two', '00f067aa0ba90202')];
        $oneSpan = strlen(json_encode(OtelTracePayload::wrap([$spans[0]], 'pilot'), JSON_THROW_ON_ERROR));
        $mock = MockClient::global([...array_fill(0, 3, MockResponse::make([], 503)), MockResponse::make([], 200), MockResponse::make([], 200)]);
        $exporter = new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class), maxRequestBytes: $oneSpan);

        $exporter->export($spans);
        $exporter->export([exportedSpan('three', '00f067aa0ba90203')]);

        // The first batch's three tries; the rest wait out the pause.
        $mock->assertSentCount(3);
        Log::shouldHaveReceived('warning')
            ->with('Langfuse export is paused after a failure; dropping observations until it resumes.', \Mockery::any())
            ->once();

        $this->travel(31)->seconds();
        // Same-length name, so it fits the one-span request cap.
        $exporter->export([exportedSpan('six', '00f067aa0ba90204')]);

        $mock->assertSentCount(4);
        expect(sentSpanNames($mock->getLastResponse()))->toBe(['six']);
    });

    it('shares the pause with other processes through the cache', function (): void {
        MockClient::global([MockResponse::make([], 503)]);
        new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class))->export([exportedSpan('one', '00f067aa0ba90201')]);

        // Another process: a fresh pause object, the same cache.
        expect(new ExportPause()->isPaused())->toBeTrue();
    });

    it('can be switched off', function (): void {
        Config::set('langfuse.export_pause_seconds', 0);
        $mock = MockClient::global([MockResponse::make([], 500), MockResponse::make([], 200)]);
        $exporter = new HttpExporter(app(LangfuseConnector::class), app(ExportPause::class));

        $exporter->export([exportedSpan('one', '00f067aa0ba90201')]);
        $exporter->export([exportedSpan('two', '00f067aa0ba90202')]);

        $mock->assertSentCount(2);
    });
});
