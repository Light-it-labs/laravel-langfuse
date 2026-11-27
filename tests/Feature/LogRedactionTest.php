<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use ArrayObject;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\LangfusePrompts;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Prompts\PromptRequestFailed;
use Lightit\Langfuse\Requests\CreatePromptRequest;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Apps relay every log line to third parties such as Sentry breadcrumbs, and a Saloon
 * RequestException message quotes the response body, which can echo the prompts and outputs sent.
 * So no log line may carry an exception message or a body: only identifiers, the exception class
 * and the HTTP status.
 */
const ECHOED_CONTENT = 'synthetic-echoed-prompt-7f3a';

/**
 * @return ArrayObject<int, MessageLogged>
 */
function capturedLogs(): ArrayObject
{
    $logs = new ArrayObject();
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($logs): void {
        $logs[] = $event;
    });

    return $logs;
}

/**
 * @param ArrayObject<int, MessageLogged> $logs
 */
function loggedText(ArrayObject $logs): string
{
    return (string) json_encode(array_map(
        static fn (MessageLogged $event): array => [$event->level, $event->message, $event->context],
        $logs->getArrayCopy(),
    ));
}

/**
 * @param ArrayObject<int, MessageLogged> $logs
 *
 * @return array<string, mixed>
 */
function contextOf(ArrayObject $logs, string $message): array
{
    foreach ($logs as $event) {
        if ($event->message === $message) {
            return $event->context;
        }
    }

    throw new RuntimeException("Nothing logged '{$message}'.");
}

function connectionFailure(): \Closure
{
    return static fn (PendingRequest $pending): never => throw new FatalRequestException(new RuntimeException(ECHOED_CONTENT), $pending);
}

function refusedRequest(): RequestException
{
    try {
        app(LangfuseConnector::class)->send(new GetPromptRequest('support/system'));
    } catch (RequestException $exception) {
        return $exception;
    }

    throw new RuntimeException('Langfuse accepted the request.');
}

function redactionSpan(): OtelSpan
{
    return new OtelSpan(
        traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
        spanId: '00f067aa0ba902b7',
        parentSpanId: null,
        name: 'SupportAgent',
        startTimeUnixNano: '1789689600000000000',
        endTimeUnixNano: '1789689601500000000',
        attributes: [],
    );
}

beforeEach(function (): void {
    Config::set('logging.default', 'null');
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    Config::set('langfuse.prompts.label', null);
    Cache::flush();
    Sleep::fake(syncWithCarbon: true);
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('logs a tracing failure by class and status, never the Saloon message quoting the body', function (): void {
    MockClient::global([GetPromptRequest::class => MockResponse::make(['message' => ECHOED_CONTENT], 400)]);
    $failure = refusedRequest();
    expect($failure->getMessage())->toContain(ECHOED_CONTENT);

    app()->instance(Exporter::class, new class ($failure) implements Exporter {
        public function __construct(private readonly RequestException $failure)
        {
        }

        public function export(array $spans): void
        {
            throw $this->failure;
        }
    });
    $logs = capturedLogs();
    $tracer = app(Tracer::class);

    $tracer->startObservation('work')->end();
    $tracer->flush();

    expect(contextOf($logs, 'Langfuse tracing failed.'))->toBe(['exception' => $failure::class, 'status' => 400])
        ->and(loggedText($logs))->not->toContain(ECHOED_CONTENT);
});

it('logs a prompt fetch that Langfuse refused without its body', function (): void {
    MockClient::global([GetPromptRequest::class => MockResponse::make(['message' => ECHOED_CONTENT], 400)]);
    $logs = capturedLogs();

    expect(app(LangfusePrompts::class)->getPrompt('support/system', fallback: 'Fallback.')->isFallback)->toBeTrue()
        ->and(contextOf($logs, "Returning fallback prompt for 'support/system-label:production' due to fetch error."))
        ->toBe(['exception' => PromptRequestFailed::class, 'status' => 400])
        ->and(loggedText($logs))->not->toContain(ECHOED_CONTENT);
});

it('logs a prompt fetch that could not reach Langfuse without the connection error', function (): void {
    MockClient::global([GetPromptRequest::class => connectionFailure()]);
    $logs = capturedLogs();

    app(LangfusePrompts::class)->getPrompt('support/system', fallback: 'Fallback.');

    expect(contextOf($logs, "Error while fetching prompt 'support/system-label:production'."))
        ->toBe(['exception' => PromptRequestFailed::class, 'status' => null])
        ->and(loggedText($logs))->not->toContain(ECHOED_CONTENT);
});

it('logs a refused prompt write without its body', function (): void {
    MockClient::global([CreatePromptRequest::class => MockResponse::make(['message' => ECHOED_CONTENT], 400)]);
    $logs = capturedLogs();

    expect(fn () => app(LangfusePrompts::class)->createPrompt('support/system', 'x'))->toThrow(PromptRequestFailed::class)
        ->and(contextOf($logs, "Error while writing Langfuse prompt 'support/system'."))
        ->toBe(['exception' => PromptRequestFailed::class, 'status' => 400])
        ->and(loggedText($logs))->not->toContain(ECHOED_CONTENT);
});

it('logs a failed export without the response body or the connection error', function (): void {
    MockClient::global([
        MockResponse::make(['message' => ECHOED_CONTENT], 400),
        connectionFailure(),
        connectionFailure(),
        connectionFailure(),
    ]);
    $logs = capturedLogs();

    app(HttpExporter::class)->export([redactionSpan()]);
    app(HttpExporter::class)->export([redactionSpan()]);

    expect(array_map(static fn (MessageLogged $event): string => $event->message, $logs->getArrayCopy()))
        ->toContain('Failed to export span batch code: 400, reason: Bad Request')
        ->toContain('Failed to export span batch due to timeout, max retries or shutdown.')
        ->and(loggedText($logs))->not->toContain(ECHOED_CONTENT);
});
