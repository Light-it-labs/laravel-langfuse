# lightit/laravel-langfuse

## Set it up with Claude Code

Copy this into Claude Code from your app's repository:

````text
Add Langfuse tracing to this Laravel app with lightit/laravel-langfuse. The repository is private, so read its README with `gh repo view Light-it-labs/laravel-langfuse` and follow it.

1. Check that the app runs PHP 8.4+, Laravel 13 and laravel/ai ^1.2. If laravel/ai is older, stop and tell me what upgrading would involve before changing anything.
2. Add the private VCS repository https://github.com/Light-it-labs/laravel-langfuse to composer.json and run `composer require lightit/laravel-langfuse`. If Composer can't read the repository, tell me to run `gh auth login` and stop. If CI or a Docker build runs `composer install`, give it the GitHub App token as the README shows.
3. Add LANGFUSE_BASE_URL="https://langfuse.lightitlabs.com", LANGFUSE_PUBLIC_KEY, LANGFUSE_SECRET_KEY and LANGFUSE_TRACING_ENVIRONMENT to .env.example with empty keys. Never write or ask for real keys: add the same variables to .env empty, and I'll paste the keys there myself.
4. Leave LANGFUSE_CAPTURE_CONTENT off. Prompts can contain patient data, and only projects cleared for it turn it on.
5. Find where the app knows the signed-in user and, if there is one, the conversation or session id. Wrap the request in Langfuse::propagateAttributes with userId and sessionId, in a middleware, as the README shows. Use ids, never names or emails.
6. If the app's tests call agents, show me how Langfuse::fake() and assertNoContentSent() would fit, without changing existing tests.
7. Run the test suite, then summarize what you changed and what I still have to do: ask for a Langfuse organization for the product, get access through Vanta, and create the project's API keys.
````

## Connect your app to Light-it's Langfuse

1. Ask for a Langfuse organization for your product on Light-it's Langfuse, https://langfuse.lightitlabs.com.
2. Request access through Vanta. Once it is granted, sign in to https://langfuse.lightitlabs.com.
3. In your organization, create a project, then its API keys under *Settings → API Keys → Create new API keys*.
4. Add the package's private repository to your app's `composer.json` and install it:

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/Light-it-labs/laravel-langfuse" }
   ]
   ```

   ```bash
   composer require lightit/laravel-langfuse
   ```

   Composer needs read access to the repository. Locally your GitHub login is enough (`gh auth login`, or `composer config --global github-oauth.github.com <token>`).

   In GitHub Actions, the `lightit-langfuse-sdk-reader` GitHub App reads it. Its ID and private key are the organization secrets `LANGFUSE_SDK_APP_ID` and `LANGFUSE_SDK_APP_PRIVATE_KEY`, available to every Light-it-labs repository, so there is nothing to request. Mint a one-hour token before `composer install`:

   ```yaml
   - uses: actions/create-github-app-token@v3
     id: app-token
     with:
       app-id: ${{ secrets.LANGFUSE_SDK_APP_ID }}
       private-key: ${{ secrets.LANGFUSE_SDK_APP_PRIVATE_KEY }}
       owner: Light-it-labs
       repositories: laravel-langfuse

   - name: Install Composer dependencies
     env:
       COMPOSER_AUTH: '{"github-oauth":{"github.com":"${{ steps.app-token.outputs.token }}"}}'
     run: composer install
   ```

   When `composer install` runs inside a Docker build, pass the same `COMPOSER_AUTH` as a build secret so the token stays out of the image layers: `secrets: composer_auth=...` on `docker/build-push-action`, and `RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH composer install` in the Dockerfile.
5. Put the keys in your app's `.env`:

   ```dotenv
   LANGFUSE_BASE_URL="https://langfuse.lightitlabs.com"
   LANGFUSE_PUBLIC_KEY=pk-lf-...
   LANGFUSE_SECRET_KEY=sk-lf-...
   LANGFUSE_TRACING_ENVIRONMENT=production   # or staging, local...
   ```

6. Run any `laravel/ai` agent and its trace shows up in your project. You don't change any code.

If either key is missing, tracing stays off and a warning is logged, as in Python. Prompts and model answers are only sent once you turn on [content capture](#content-capture-is-off-by-default-phi).

## What it is

Langfuse tracing and prompt management for [`laravel/ai`](https://github.com/laravel/ai). It behaves like the official [Langfuse Python SDK](https://langfuse.com/docs/sdk/python) v5, with the same traces, attributes, API and configuration, so a Laravel trace reads in Langfuse the way a Python one does. Where PHP or Laravel can't do what Python does, it differs, and [those differences](#differences-from-the-python-sdk) are listed at the end.

Each `laravel/ai` agent call produces an agent observation, one generation per model call with its input, output, usage and cost, and one observation per tool call.

Requirements: PHP 8.4+, Laravel 13, `laravel/ai` ^1.2.

## Configure

### Content capture is off by default (PHI)

Prompts and model answers can contain patient data, so by default they stay in the app. Langfuse still shows each trace's agent, generations and tools with their timings, model, tokens, cost and errors, but their input and output are empty. Turn content on only in projects cleared to send it:

```dotenv
LANGFUSE_CAPTURE_CONTENT=true
```

With content on, a mask can rewrite every input, output and metadata value before it leaves the app:

```php
use Lightit\Langfuse\Facades\Langfuse;

Langfuse::mask(fn (mixed $data): mixed => Redactor::redact($data));
```

If the mask throws, the value is replaced, never sent.

### Other settings

These are read the same way the Python SDK reads them. To see every setting, publish the config file with `php artisan vendor:publish --tag=langfuse-config`.

| Variable | Default | |
|---|---|---|
| `LANGFUSE_TRACING_ENABLED` | `true` | Only `false` (any case) turns tracing off |
| `LANGFUSE_SAMPLE_RATE` | `1.0` | Per trace, deterministic from the trace id |
| `LANGFUSE_RELEASE` | CI commit variables | As in Python (`GITHUB_SHA` and others) |
| `LANGFUSE_TIMEOUT` | `5` | Seconds per export, retries included |
| `LANGFUSE_DEBUG` | `false` | Logs span names, ids and export status, never content |
| `LANGFUSE_EXPORT` | `deferred` | `deferred` sends after the response or job; `queue` hands batches, and scores, to jobs |
| `LANGFUSE_EXPORT_PAUSE_SECONDS` | `30` | After a failed export, skip span exports this long (scores are still tried) |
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

Streaming, failover, queued agents, sub-agents and tool approvals are traced too. Generations are named and record usage keys (`input`, `input_cached_tokens`, `output`, `output_reasoning_tokens`, `total`) as Python's OpenAI integration does, so Langfuse prices them the same way. A queued job continues the trace that dispatched it, and Octane, queue workers and long-running commands each export their own traces.

A failure inside the package is logged and swallowed; it never reaches the app.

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

## Scores

Scores record how good a trace, an observation or a session was: user feedback, an evaluator's verdict, a correction. They follow Python's `create_score`, `span.score` and `span.score_trace`:

```php
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Scores\ScoreDataType;

// On an observation you hold, or its whole trace
$span->score(name: 'accuracy', value: 0.92, comment: 'Minor irrelevant details');
$span->scoreTrace(name: 'resolved', value: true, dataType: ScoreDataType::Boolean);

// The current observation or trace, inside observe() or startAsCurrentObservation()
Langfuse::scoreCurrentSpan(name: 'relevance', value: 0.85);
Langfuse::scoreCurrentTrace(name: 'overall_quality', value: 0.95);

// By id, from anywhere: a feedback endpoint, a queued evaluator
Langfuse::createScore(
    name: 'user-feedback',
    value: 'helpful',
    traceId: $traceId,
    observationId: $observationId,  // optional; needs traceId
    scoreId: "feedback-{$message->id}",  // optional; sending it again updates the score
);
Langfuse::createScore(name: 'session-rating', value: 4, sessionId: $conversation->id);
```

- `NUMERIC` and `BOOLEAN` take a number (`true` is sent as `1.0`), `CATEGORICAL`, `TEXT` and `CORRECTION` a string. Without `dataType`, Langfuse infers NUMERIC or CATEGORICAL from the value.
- A score is buffered and sent with the request's or job's observations, after the response. It goes to `POST /api/public/scores` in batches of up to 15, as in Python, with up to three tries within `LANGFUSE_TIMEOUT` if Langfuse is briefly unavailable. A flush stops at the first batch Langfuse can't take, so an outage costs it one timeout. Only a buffer that reaches `LANGFUSE_FLUSH_AT` scores is sent before the request ends.
- Scores ignore the span export pause, and a failed score batch doesn't pause span exports.
- In queue mode each batch goes through `ExportScoresJob`, encrypted with the app key because comments and metadata aren't masked. It retries for about four minutes before giving up and never fails the queue.
- A score Langfuse rejects is logged (counts only) and dropped; nothing is ever thrown. A `CORRECTION` score is stored under the name `output`, whatever name it was sent with. Langfuse checks a `configId` later, on its side, and silently drops a score whose config doesn't exist.
- If your app binds its own `Exporter`, scores go through it when it also implements `Lightit\Langfuse\Export\ScoreExporter`; otherwise they take the configured transport.
- A score is sent only while tracing is on and both keys are set, and is dropped with its trace when `LANGFUSE_SAMPLE_RATE` samples the trace out. Session and dataset run scores are always kept.
- Its environment is `environment:` if given, else the scored observation's (a propagated one), else `LANGFUSE_TRACING_ENVIRONMENT`.
- **The comment, the metadata and a string value are sent as given**, as in Python: neither the mask nor `LANGFUSE_CAPTURE_CONTENT` applies to them. Put ids and labels there, never patient data.

## Prompt management

```php
$prompt = Langfuse::getPrompt('support/system', fallback: 'You support {{product}}.');

$instructions = $prompt->compile(product: 'Acme');
```

Prompts are kept in Laravel's cache, refreshed in the background and retried like Python's. Generations started while a fetched prompt is in use are linked to it in Langfuse, and a fallback is never linked. `createPrompt`, `updatePrompt` and `clearPromptCache` are available as well.

## Testing your app

```php
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Testing\RecordedScore;

$fake = Langfuse::fake();

(new SupportAgent())->prompt('Where is my order?');

$fake->assertObservation('SupportAgent')
    ->assertObservationCount(3)
    ->assertNoContentSent();   // the PHI guard

$fake->assertScored('user-feedback', fn (RecordedScore $score) => $score->value === 'helpful')
    ->assertNotScored('accuracy');
// or ->assertNothingScored(), and $fake->scores() to inspect them
```

The fake only replaces the exporter, so listeners, capture, masking and sampling run as they do in production. It records observations in the shape Langfuse reads back, and scores as they were sent. `assertNoContentSent()` checks observations only: a score's comment and metadata are never masked, so keeping them free of PHI is up to the code that writes them.

## Differences from the Python SDK

Each of these comes from something PHP or Laravel can't do the Python way, or from an explicit decision:

- PHP has no background thread, so spans are exported when the request, job or command ends. After a failed export, exports pause for `LANGFUSE_EXPORT_PAUSE_SECONDS`, so a Langfuse outage costs one timeout instead of one per request.
- Observations still open when the request or job ends are closed at level WARNING; otherwise PHP would lose them.
- Closures stand in for decorators and context managers.
- The prompt cache is Laravel's cache, shared across processes, where Python keeps one per process.
- Content capture is off by default because of PHI; Python captures by default.
- An invalid setting logs a warning and falls back to its default; Python raises at start-up.
- Spans travel as OTLP/JSON instead of protobuf.
- Scores are sent when the request or job ends rather than by a background thread within a second. Their three tries share `LANGFUSE_TIMEOUT` instead of each getting it, so a Langfuse that hangs gets one try, and a flush stops at the first batch that fails. In queue mode a batch Langfuse could not take is retried by the queue for about four minutes, where Python drops it after three tries. Use queue mode where losing a score matters.
- A rejected score batch is logged with its counts only; Python also logs the server's messages, which can quote what was sent.
- A score's timestamp is always a `DateTimeInterface`, so there is no naive time to read as UTC.

To Langfuse, the package presents itself as the Python SDK 5.0.2 (scope `langfuse-sdk`), so Langfuse processes its spans and metadata the same way it processes Python's.

## Upgrading

### To the release with scores

Nothing changes for code that only traces. Two things to check:

- An app that binds its own `Exporter` (to redact or record spans) should also implement `Lightit\Langfuse\Export\ScoreExporter` on it, or scores bypass it and go out over the configured transport.
- `Tracer`'s constructor takes an optional third argument, a `ScoreExporter`. A tracer built by hand without it sends scores through its exporter when that can take them, else through the container's.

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

Use synthetic data in tests and against any Langfuse, never real patient data.
