<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Support\Settings;
use Lightit\Langfuse\Tracing\Tracer;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

const CONFIG_ENV_KEYS = [
    'LANGFUSE_BASE_URL', 'LANGFUSE_HOST', 'LANGFUSE_TRACING_ENABLED', 'LANGFUSE_DEBUG', 'LANGFUSE_RELEASE',
    'RENDER_GIT_COMMIT', 'CI_COMMIT_SHA', 'CIRCLE_SHA1', 'SOURCE_VERSION', 'TRAVIS_COMMIT', 'GIT_COMMIT',
    'GITHUB_SHA', 'BITBUCKET_COMMIT', 'BUILD_SOURCEVERSION', 'DRONE_COMMIT_SHA',
];

/**
 * The package config as the given environment produces it.
 *
 * @param array<string, string> $env
 *
 * @return array<string, mixed>
 */
function configUnder(array $env): array
{
    foreach (CONFIG_ENV_KEYS as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    foreach ($env as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return require __DIR__ . '/../../config/langfuse.php';
    } finally {
        foreach (array_keys($env) as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }
}

function configSpan(): OtelSpan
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

function configPending(Response $response): PendingRequest
{
    $pending = $response->getPendingRequest();
    assert($pending instanceof PendingRequest);

    return $pending;
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'http://langfuse.test');
    Config::set('langfuse.public_key', 'pk-lf-test');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

describe('environment variables, read as the Python SDK reads them', function (): void {
    it('takes the host from LANGFUSE_BASE_URL, then LANGFUSE_HOST, then Langfuse Cloud', function (): void {
        expect(configUnder(['LANGFUSE_BASE_URL' => 'https://base.test', 'LANGFUSE_HOST' => 'https://host.test'])['host'])->toBe('https://base.test')
            ->and(configUnder(['LANGFUSE_BASE_URL' => '', 'LANGFUSE_HOST' => 'https://host.test'])['host'])->toBe('https://host.test')
            ->and(configUnder([])['host'])->toBe('https://cloud.langfuse.com');
    });

    it('switches tracing off only for "false", in any case', function (): void {
        expect(configUnder([])['tracing_enabled'])->toBeTrue()
            ->and(configUnder(['LANGFUSE_TRACING_ENABLED' => '0'])['tracing_enabled'])->toBeTrue()
            ->and(configUnder(['LANGFUSE_TRACING_ENABLED' => ''])['tracing_enabled'])->toBeTrue()
            ->and(configUnder(['LANGFUSE_TRACING_ENABLED' => 'off'])['tracing_enabled'])->toBeTrue()
            ->and(configUnder(['LANGFUSE_TRACING_ENABLED' => 'FALSE'])['tracing_enabled'])->toBeFalse();
    });

    it('turns debug logging on only for "true", in any case', function (): void {
        expect(configUnder([])['debug'])->toBeFalse()
            ->and(configUnder(['LANGFUSE_DEBUG' => '1'])['debug'])->toBeFalse()
            ->and(configUnder(['LANGFUSE_DEBUG' => 'True'])['debug'])->toBeTrue();
    });

    it('falls back from LANGFUSE_RELEASE to the CI commit variables in Python\'s order', function (): void {
        expect(configUnder(['LANGFUSE_RELEASE' => 'rel-1', 'GITHUB_SHA' => 'abc'])['release'])->toBe('rel-1')
            ->and(configUnder(['LANGFUSE_RELEASE' => '', 'GITHUB_SHA' => 'gh', 'CI_COMMIT_SHA' => 'gl'])['release'])->toBe('gl')
            ->and(configUnder(['DRONE_COMMIT_SHA' => 'drone'])['release'])->toBe('drone')
            ->and(configUnder([])['release'])->toBeNull();
    });
});

describe('the export request', function (): void {
    it('sends the public key header, and lets additional headers replace defaults in any case', function (): void {
        Config::set('langfuse.additional_headers', ['X-Langfuse-Ingestion-Version' => '5', 'x-proxy-auth' => 'secret']);
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan()]);

        $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
            $headers = configPending($response)->headers()->all();

            return $headers['x-langfuse-public-key'] === 'pk-lf-test'
                && $headers['X-Langfuse-Ingestion-Version'] === '5'
                && ! isset($headers['x-langfuse-ingestion-version'])
                && $headers['x-proxy-auth'] === 'secret';
        });
    });

    it('honours LANGFUSE_OTEL_TRACES_EXPORT_PATH', function (): void {
        Config::set('langfuse.otel_traces_export_path', 'custom/otel/traces');
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan()]);

        $mock->assertSent(fn (ExportTracesRequest $request, Response $response): bool => configPending($response)->getUrl() === 'http://langfuse.test/custom/otel/traces');
    });

    it('sends plain JSON when compression is "none", skipping an invalid value first', function (): void {
        Config::set('langfuse.otel_compression', ['deflate', 'NONE', 'gzip']);
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan()]);

        $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
            $pending = configPending($response);
            $body = json_decode((string) $pending->body()?->all(), true);

            return $pending->headers()->get('Content-Encoding') === null
                && is_array($body) && $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['name'] === 'SupportAgent';
        });
    });

    it('defaults to gzip', function (): void {
        Config::set('langfuse.otel_compression', [null, 'bogus', null]);

        expect(Settings::gzip())->toBeTrue();
    });

    it('caps a request at LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES', function (): void {
        $oneSpan = strlen(json_encode(OtelTracePayload::wrap([configSpan()], 'laravel'), JSON_THROW_ON_ERROR));
        Config::set('app.name', 'laravel');
        Config::set('langfuse.otel_max_batch_size_bytes', (string) $oneSpan);
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan(), configSpan()]);

        $mock->assertSentCount(2);
    });

    it('reads the batch cap only as a positive whole number, else 64 MiB', function (): void {
        Log::spy();

        foreach (['1e6', '-5', '0', '12.5'] as $invalid) {
            Config::set('langfuse.otel_max_batch_size_bytes', $invalid);
            expect(Settings::positiveInteger('langfuse.otel_max_batch_size_bytes', 64))->toBe(64);
        }

        Config::set('langfuse.otel_max_batch_size_bytes', ' 2048 ');
        expect(Settings::positiveInteger('langfuse.otel_max_batch_size_bytes', 64))->toBe(2048);
        Log::shouldHaveReceived('warning')->times(4);
    });

    it('logs each span and export at debug level when LANGFUSE_DEBUG is on', function (): void {
        Log::spy();
        Config::set('langfuse.debug', true);
        MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan()]);

        Log::shouldHaveReceived('debug')->withArgs(static fn (string $message, array $context): bool => $message === 'Langfuse span queued for export.'
            && $context['spanId'] === '00f067aa0ba902b7');
        Log::shouldHaveReceived('debug')->withArgs(static fn (string $message, array $context): bool => $message === 'Langfuse export sent.'
            && $context['status'] === 200);
    });

    it('stays quiet at debug level by default', function (): void {
        Log::spy();
        MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

        app(HttpExporter::class)->export([configSpan()]);

        Log::shouldNotHaveReceived('debug');
    });
});

it('still exports under garbage export settings', function (): void {
    Log::spy();
    Config::set('langfuse.otel_compression', 42);
    Config::set('langfuse.additional_headers', 'nope');
    Config::set('langfuse.otel_traces_export_path', ['x']);
    Config::set('langfuse.otel_max_batch_size_bytes', 'big');
    Config::set('langfuse.debug', 'maybe');
    $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);

    app(HttpExporter::class)->export([configSpan()]);

    $mock->assertSent(fn (ExportTracesRequest $request, Response $response): bool => configPending($response)->getUrl() === 'http://langfuse.test/api/public/otel/v1/traces'
        && configPending($response)->headers()->get('Content-Encoding') === 'gzip');
});

describe('the resource', function (): void {
    it('carries the environment and release, as the Python SDK stamps them', function (): void {
        Config::set('langfuse.environment', 'staging');
        Config::set('langfuse.release', 'rel-1');

        $attributes = array_column(OtelTracePayload::wrap([], 'pilot')['resourceSpans'][0]['resource']['attributes'], 'value', 'key');

        expect($attributes['langfuse.environment'])->toBe(['stringValue' => 'staging'])
            ->and($attributes['langfuse.release'])->toBe(['stringValue' => 'rel-1']);
    });

    it('leaves out a release that is not set', function (): void {
        Config::set('langfuse.release', null);

        $keys = array_column(OtelTracePayload::wrap([], 'pilot')['resourceSpans'][0]['resource']['attributes'], 'key');

        expect($keys)->not->toContain('langfuse.release');
    });
});

describe("the Python SDK's start-up messages", function (): void {
    beforeEach(function (): void {
        Tracer::forgetReportedConfiguration();
        app()->forgetScopedInstances();
        Log::spy();
    });

    it('warns once per process that a missing key disables the client', function (): void {
        Config::set('langfuse.public_key', 'pk-lf-x');
        Config::set('langfuse.secret_key', '');

        app(Tracer::class);
        app()->forgetScopedInstances();
        app(Tracer::class);

        Log::shouldHaveReceived('warning')->once()->with('Authentication error: Langfuse client initialized without secret_key. Client will be disabled. Provide a secret_key parameter or set LANGFUSE_SECRET_KEY environment variable. ');
    });

    it('notes at info level that tracing is switched off', function (): void {
        Config::set('langfuse.public_key', 'pk-lf-x');
        Config::set('langfuse.secret_key', 'sk-lf-x');
        Config::set('langfuse.tracing_enabled', false);

        app(Tracer::class);

        Log::shouldHaveReceived('info')->once()->with('Configuration: Langfuse tracing is explicitly disabled. No data will be sent to the Langfuse API.');
        Log::shouldNotHaveReceived('warning');
    });
});
