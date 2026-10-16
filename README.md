# lightit/laravel-langfuse

## Connect your app to Light-it's Langfuse

1. **Ask for a Langfuse organization for your product** on Light-it's Langfuse, https://langfuse.lightitlabs.com.
2. **Get access through Vanta.** Once it is granted, sign in to https://langfuse.lightitlabs.com.
3. **Create a project and its API keys** in your organization: open the project, then *Settings → API Keys → Create new API keys*.
4. **Install the package.** It lives in a private repository, so add it to your app's `composer.json`:

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/Light-it-labs/laravel-langfuse" }
   ]
   ```

   ```bash
   composer require lightit/laravel-langfuse
   ```

   Composer needs read access to the repository. Locally, your GitHub login is enough (`gh auth login`, or `composer config --global github-oauth.github.com <token>`). In CI, give the job a token that can read it, for example `COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'`.
5. **Set the keys** in your app's `.env`:

   ```dotenv
   LANGFUSE_BASE_URL="https://langfuse.lightitlabs.com"
   LANGFUSE_PUBLIC_KEY=pk-lf-...
   LANGFUSE_SECRET_KEY=sk-lf-...
   LANGFUSE_TRACING_ENVIRONMENT=production   # or staging, local...
   ```

6. **Run any `laravel/ai` agent.** Its trace shows up in your project. No code changes are needed.

Without both keys, tracing is off and a warning is logged, as in Python. Prompts and model answers are not sent unless you turn content capture on; see [Content capture](#content-capture-is-off-by-default-phi).

## What it is

Langfuse tracing and prompt management for [`laravel/ai`](https://github.com/laravel/ai). It behaves like the official [Langfuse Python SDK](https://langfuse.com/docs/sdk/python) v5: the same traces, attributes, API and configuration, so a Laravel trace reads in Langfuse exactly as a Python one does. It only differs where PHP or Laravel makes Python's behaviour impossible; those differences are listed below.

Every `laravel/ai` agent call is traced: the agent, one generation per model call (with input, output, usage and cost), and each tool call.

Requirements: PHP 8.4+, Laravel 13, `laravel/ai` ^1.2.

## Configure

### Content capture is off by default (PHI)

Prompts and model answers can contain patient data, so by default they are not sent. Langfuse still shows each trace's structure (agent, generations, tools), timings, model, tokens, cost and errors, but the input and output of agents, generations and tools are empty. Turn content on only in projects cleared to send it:

```dotenv
LANGFUSE_CAPTURE_CONTENT=true
```

With content on, a mask can rewrite every input, output and metadata value before it leaves the app:

```php
use Lightit\Langfuse\Facades\Langfuse;

Langfuse::mask(fn (mixed $data): mixed => Redactor::redact($data));
```

The mask fails closed: if it throws, the value is replaced instead of sent.

### Other settings

They are read the same way as in the Python SDK. Publish the config file to see them all (`php artisan vendor:publish --tag=langfuse-config`).

| Variable | Default | |
|---|---|---|
| `LANGFUSE_TRACING_ENABLED` | `true` | Only `false` (any case) turns tracing off |
| `LANGFUSE_SAMPLE_RATE` | `1.0` | Per trace, deterministic from the trace id |
| `LANGFUSE_RELEASE` | CI commit variables | As in Python (`GITHUB_SHA` and others) |
| `LANGFUSE_TIMEOUT` | `5` | Seconds per export, retries included |
| `LANGFUSE_DEBUG` | `false` | Logs span names, ids and export status, never content |
| `LANGFUSE_EXPORT` | `deferred` | `deferred` sends after the response or job; `queue` hands batches to a job |
| `LANGFUSE_EXPORT_PAUSE_SECONDS` | `30` | After a failed export, skip exports this long |
| `OTEL_SERVICE_NAME`, `OTEL_RESOURCE_ATTRIBUTES` | | As OpenTelemetry reads them |

## What gets traced

Each `laravel/ai` agent call becomes:

```
DemoAgent                     agent: prompt, tools, final answer
├ OpenAI-generation           the exact request body, output items, usage, cost
├ LookupOrder                 tool: arguments and result
├ OpenAI-generation
└ ...
```

- Streaming, failover, queued agents, sub-agents and tool approvals are covered.
- Generations are named, and record usage keys (`input`, `input_cached_tokens`, `output`, `output_reasoning_tokens`, `total`), as Python's OpenAI integration does, so Langfuse prices them the same way.
- Queued jobs continue the trace that dispatched them.
- Octane, queue workers and long-running commands each export their own traces.
- Tracing never breaks the app: every failure inside the package is logged and swallowed.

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

## Prompt management

```php
$prompt = Langfuse::getPrompt('support/system', fallback: 'You support {{product}}.');

$instructions = $prompt->compile(product: 'Acme');
```

Prompts are cached in Laravel's cache, refreshed in the background, and retried like Python's. Generations started while a fetched prompt is in use are linked to it in Langfuse; fallbacks are never linked. `createPrompt`, `updatePrompt` and `clearPromptCache` are there too.

## Testing your app

```php
use Lightit\Langfuse\Facades\Langfuse;

$fake = Langfuse::fake();

(new SupportAgent())->prompt('Where is my order?');

$fake->assertObservation('SupportAgent')
    ->assertObservationCount(3)
    ->assertNoContentSent();   // the PHI guard
```

The fake only swaps the exporter, so listeners, capture, masking and sampling all run for real. What it records has the shape Langfuse reads back.

## Differences from the Python SDK

Kept on purpose, each because PHP or Laravel leaves no other option, or by explicit decision:

- **No background thread.** Spans are exported when the request, job or command ends. After a failed export, exports pause for `LANGFUSE_EXPORT_PAUSE_SECONDS`, so a down Langfuse costs one timeout, not one per request.
- **Open observations are ended for you** when the request or job ends, at level WARNING, since PHP would otherwise lose them.
- **Closures instead of decorators and context managers.**
- **The prompt cache is Laravel's cache**, shared across processes, instead of a per-process cache.
- **Content capture is off by default** (PHI); Python captures by default.
- **Invalid settings warn and fall back** to their default; Python raises at start-up.
- **OTLP/JSON** instead of protobuf.

The SDK presents itself to Langfuse as the Python SDK 5.0.2 (scope `langfuse-sdk`), so Langfuse processes its spans, metadata included, exactly as it processes Python's.

## Developing

```bash
composer install
composer test        # Pest
composer analyse     # PHPStan
```

The end-to-end suite and the Python parity check run against a local Langfuse ([`docker/langfuse`](docker/langfuse/README.md)):

```bash
docker compose -f docker/langfuse/compose.yml up -d
composer test:e2e
composer parity      # same scenarios through langfuse==5.0.2 and this package, read back and diffed
```

Only use synthetic data in tests and against any Langfuse, never real patient data.
