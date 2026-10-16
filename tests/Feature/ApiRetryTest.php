<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Requests\GetProjectsRequest;
use RuntimeException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * The public API is retried as the Python SDK's generated client (`api/core/http_client.py`)
 * retries it.
 */
beforeEach(function (): void {
    Config::set('langfuse.host', 'https://langfuse.example.test');
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Sleep::fake();
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

function projectsAnswering(int $status, array $headers = []): MockClient
{
    return MockClient::global([GetProjectsRequest::class => MockResponse::make(['message' => 'x'], $status, $headers)]);
}

it('retries 408, 409, 429 and any 5xx twice', function (int $status): void {
    $mock = projectsAnswering($status);

    expect(fn () => (new LangfuseConnector())->send(new GetProjectsRequest()))->toThrow(RequestException::class);
    $mock->assertSentCount(3);
})->with([408, 409, 429, 500, 501, 503]);

it('does not retry other 4xx', function (int $status): void {
    $mock = projectsAnswering($status);

    expect(fn () => (new LangfuseConnector())->send(new GetProjectsRequest()))->toThrow(RequestException::class);
    $mock->assertSentCount(1);
    Sleep::assertNeverSlept();
})->with([400, 401, 403, 404, 422]);

it('does not retry a connection error', function (): void {
    $attempts = 0;
    MockClient::global([
        GetProjectsRequest::class => static function (PendingRequest $request) use (&$attempts): never {
            $attempts++;

            throw new FatalRequestException(new RuntimeException('refused'), $request);
        },
    ]);

    expect(fn () => (new LangfuseConnector())->send(new GetProjectsRequest()))->toThrow(FatalRequestException::class)
        ->and($attempts)->toBe(1);
});

it('backs off exponentially from one second with ±10% jitter', function (): void {
    projectsAnswering(503);
    $slept = [];
    Sleep::whenFakingSleep(function ($duration) use (&$slept): void {
        $slept[] = $duration->totalMicroseconds / 1_000_000;
    });

    rescue(fn () => (new LangfuseConnector())->send(new GetProjectsRequest()), report: false);

    expect($slept)->toHaveCount(2)
        ->and($slept[0])->toBeGreaterThanOrEqual(0.9)->toBeLessThanOrEqual(1.1)
        ->and($slept[1])->toBeGreaterThanOrEqual(1.8)->toBeLessThanOrEqual(2.2);
});

it('waits what Retry-After asks, capped at a minute', function (string $retryAfter, float $expected): void {
    projectsAnswering(429, ['Retry-After' => $retryAfter]);
    $slept = [];
    Sleep::whenFakingSleep(function ($duration) use (&$slept): void {
        $slept[] = $duration->totalMicroseconds / 1_000_000;
    });

    rescue(fn () => (new LangfuseConnector())->send(new GetProjectsRequest()), report: false);

    expect($slept[0])->toBe($expected);
})->with([
    'seconds' => ['3', 3.0],
    'capped' => ['600', 60.0],
]);

it('never retries the OTLP export, which the export pause handles instead', function (): void {
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 503)]);

    (new LangfuseConnector())->send(new ExportTracesRequest(['resourceSpans' => []]));

    $mock->assertSentCount(1);
});
