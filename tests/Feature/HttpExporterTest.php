<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

function exportedSpan(): OtelSpan
{
    return new OtelSpan(
        traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
        spanId: '00f067aa0ba902b7',
        parentSpanId: null,
        name: 'SupportAgent',
        startTimeUnixNano: '1789689600000000000',
        endTimeUnixNano: '1789689601500000000',
    );
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'http://langfuse.test');
    Config::set('app.name', 'pilot');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('posts the batch to the OTLP endpoint with the ingestion and SDK headers', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    $mock->assertSent(function (ExportTracesRequest $request, $response): bool {
        $pending = $response->getPendingRequest();
        assert($pending instanceof PendingRequest);
        $headers = $pending->headers()->all();
        $body = $pending->body()?->all();

        return $pending->getUrl() === 'http://langfuse.test/api/public/otel/v1/traces'
            && $headers['x-langfuse-ingestion-version'] === '4'
            && $headers['x-langfuse-sdk-name'] === OtelTracePayload::SDK_NAME
            && is_array($body)
            && $body['resourceSpans'][0]['scopeSpans'][0]['scope']['name'] === OtelTracePayload::SCOPE_NAME;
    });
});

it('sends nothing for an empty batch', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([]);

    $mock->assertNothingSent();
});

it('logs and swallows a failed export', function (): void {
    Log::spy();
    MockClient::global([ExportTracesRequest::class => MockResponse::make([], 400)]);

    app(HttpExporter::class)->export([exportedSpan()]);

    Log::shouldHaveReceived('warning')->once();
});
