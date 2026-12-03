# Langfuse for Laravel

[![CI](https://github.com/Light-it-labs/laravel-langfuse/actions/workflows/ci.yml/badge.svg)](https://github.com/Light-it-labs/laravel-langfuse/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

[Langfuse](https://langfuse.com) tracing and prompt management for [`laravel/ai`](https://github.com/laravel/ai), built to behave like the official [Langfuse Python SDK](https://langfuse.com/docs/sdk/python) v5.

Langfuse has official SDKs for Python and JavaScript, but not for PHP. This package fills that gap for Laravel: the same traces, attributes, API and configuration as the Python SDK, so a Laravel trace reads in Langfuse the way a Python one does, and anything you know from the Python docs carries over. Where PHP or Laravel can't do what Python does, the package differs, and [every difference](#differences-from-the-python-sdk) is listed below.

Install it, set your keys, and every `laravel/ai` agent call shows up in Langfuse with no code changes: one agent observation, a generation per model call with its input, output, usage and cost, and an observation per tool call.

## Requirements

- PHP 8.4+
- Laravel 13
- `laravel/ai` ^1.2
- Langfuse Cloud, or a self-hosted Langfuse recent enough for the Python SDK v5 (the suite runs against v4.88)

## Installation

```bash
composer require lightit/laravel-langfuse
```

Create a project in Langfuse, then its API keys under *Settings → API Keys*, and add them to `.env`:

```dotenv
LANGFUSE_PUBLIC_KEY=pk-lf-...
LANGFUSE_SECRET_KEY=sk-lf-...
LANGFUSE_BASE_URL=https://cloud.langfuse.com   # or https://us.cloud.langfuse.com, or your self-hosted URL
LANGFUSE_TRACING_ENVIRONMENT=production        # optional: staging, local...
```

Run any `laravel/ai` agent and its trace appears in your project. If either key is missing, tracing stays off and a warning is logged, as in Python.

To see every setting, publish the config file:

```bash
php artisan vendor:publish --tag=langfuse-config
```

## What gets traced

Each `laravel/ai` agent call becomes:

```
SupportAgent                  agent: prompt, tools, final answer
├ OpenAI-generation           the exact request body, output items, usage, cost
├ LookupOrder                 tool: arguments and result
├ OpenAI-generation
└ ...
```

Streaming, failover, queued agents, sub-agents and tool approvals are traced too. Generations are named and record usage keys (`input`, `input_cached_tokens`, `output`, `output_reasoning_tokens`, `total`) the way Python's OpenAI integration does, so Langfuse prices them the same way. A queued job continues the trace that dispatched it, and Octane, queue workers and long-running commands each export their own traces.

A failure inside the package is logged and swallowed; it never reaches your app.

## Your own spans

The API follows Python's, with closures where Python uses decorators and context managers:

```php
use Lightit\Langfuse\Facades\Langfuse;

// Python's @observe
$reply = Langfuse::observe('reply-to-ticket', function () use ($ticket) {
    return (new SupportAgent())->prompt($ticket->message)->text;
}, input: ['ticket' => $ticket->id]);

// Python's propagate_attributes: stamps every observation started inside
Langfuse::propagateAttributes(
    fn () => $handler->handle($request),
    userId: (string) $user->id,
    sessionId: $conversation->id,
    tags: ['support'],
);

// Manual observations
$span = Langfuse::startObservation('retrieve-context', as: 'retriever', input: $query);
$span->update(output: $documents)->end();

Langfuse::updateCurrentSpan(metadata: ['cache' => 'hit']);
Langfuse::createEvent('cache-miss');
$url = Langfuse::getTraceUrl();
```

A common place for `propagateAttributes` is a middleware, so every trace in a request carries the user and session:

```php
public function handle(Request $request, Closure $next): Response
{
    $userId = $request->user()?->getAuthIdentifier();

    return Langfuse::propagateAttributes(
        fn () => $next($request),
        userId: $userId === null ? null : (string) $userId,
        sessionId: $request->header('X-Conversation-Id'),
    );
}
```

## Prompt management

```php
$prompt = Langfuse::getPrompt('support/system', fallback: 'You support {{product}}.');

$instructions = $prompt->compile(product: 'Acme');
```

Prompts are kept in Laravel's cache, refreshed in the background and retried like Python's. Generations started while a fetched prompt is in use are linked to it in Langfuse; a fallback is never linked. `createPrompt`, `updatePrompt` and `clearPromptCache` are available as well.

## Content capture and masking

As in the Python SDK, inputs and outputs (prompts, model answers, a wrapper's return value) are sent to Langfuse. If your prompts can carry personal or regulated data, turn automatic capture off:

```dotenv
LANGFUSE_CAPTURE_CONTENT=false
```

Langfuse still shows each trace's agent, generations and tools with their timings, model, tokens, cost and errors, but their input and output are empty. Values you pass explicitly (`input:`, `output:`, `metadata:`) are always sent, as in Python.

With capture on, a mask can rewrite every input, output and metadata value before it leaves the app:

```php
use Lightit\Langfuse\Facades\Langfuse;

Langfuse::mask(fn (mixed $data): mixed => Redactor::redact($data));
```

If the mask throws, the value is replaced, never sent.

## Configuration

Settings are read the same way the Python SDK reads them, from the same environment variables where Python has one.

| Variable | Default | |
|---|---|---|
| `LANGFUSE_BASE_URL` | `https://cloud.langfuse.com` | `LANGFUSE_HOST` is read too, as in Python |
| `LANGFUSE_TRACING_ENABLED` | `true` | Only `false` (any case) turns tracing off |
| `LANGFUSE_TRACING_ENVIRONMENT` | | Unset, Langfuse files traces under `default` |
| `LANGFUSE_CAPTURE_CONTENT` | `true` | `false` keeps automatically captured inputs and outputs in the app |
| `LANGFUSE_SAMPLE_RATE` | `1.0` | Per trace, deterministic from the trace id |
| `LANGFUSE_RELEASE` | CI commit variables | As in Python (`GITHUB_SHA` and others) |
| `LANGFUSE_TIMEOUT` | `5` | Seconds per export, retries included |
| `LANGFUSE_DEBUG` | `false` | Logs span names, ids and export status, never content |
| `LANGFUSE_EXPORT` | `deferred` | `deferred` sends after the response or job; `queue` hands batches to a job |
| `LANGFUSE_EXPORT_PAUSE_SECONDS` | `30` | After a failed export, skip exports this long |
| `LANGFUSE_CA_CERT` | | A private CA to trust, as PEM content or a file path. Set, only this CA is trusted for requests to Langfuse |
| `OTEL_SERVICE_NAME`, `OTEL_RESOURCE_ATTRIBUTES` | | As OpenTelemetry reads them |

## Testing your app

```php
use Lightit\Langfuse\Facades\Langfuse;

$fake = Langfuse::fake();

(new SupportAgent())->prompt('Where is my order?');

$fake->assertObservation('SupportAgent')
    ->assertObservationCount(3)
    ->assertNoContentSent();   // passes only if no input or output left the app
```

The fake only replaces the exporter, so listeners, capture, masking and sampling run as they do in production, and it records observations in the shape Langfuse reads back.

## Differences from the Python SDK

Each of these comes from something PHP or Laravel can't do the Python way:

- PHP has no background thread, so spans are exported when the request, job or command ends. After a failed export, exports pause for `LANGFUSE_EXPORT_PAUSE_SECONDS`, so a Langfuse outage costs one timeout instead of one per request.
- Observations still open when the request or job ends are closed at level WARNING; otherwise PHP would lose them.
- Closures stand in for decorators and context managers.
- The prompt cache is Laravel's cache, shared across processes, where Python keeps one per process.
- An invalid setting logs a warning and falls back to its default; Python raises at start-up.
- Spans travel as OTLP/JSON instead of protobuf.
- `LANGFUSE_CA_CERT` has no Python counterpart, where `httpx` takes a custom client instead; an env var reaches PHP-FPM and queue workers alike.

To Langfuse, the package presents itself as the Python SDK 5.0.2 (scope `langfuse-sdk`), so Langfuse processes its spans and metadata exactly as it processes Python's.

Parity isn't a claim: `composer parity` runs the same scenarios through `langfuse==5.0.2` and through this package against a real Langfuse, reads both back and diffs them. See [Contributing](CONTRIBUTING.md).

## Contributing

Issues and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers the test suites and the Python parity check. Report security issues as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE). Built and maintained by [Light-it](https://lightit.io).
