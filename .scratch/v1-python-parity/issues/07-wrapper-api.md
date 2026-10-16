# Wrapper API

Type: grilling
Status: resolved
Blocked by: 01, 05

## Question

What is the PHP surface that stands in for the Python SDK's `@observe`, `start_as_current_observation` and `propagate_attributes` (v5 dropped `update_current_trace`; trace input and output come from the root observation)? Decide the facade and method names, closure-based versus begin/end, return values, behaviour when the closure throws, how non-LLM steps (retrieval, own tools) become observations, and how user_id, session_id, tags, metadata, version and release get set. Also decide whether anything is inferred by default (for example the authenticated user) or always explicit.

Also decide, from [Trace unit and nesting](05-trace-unit-and-nesting.md): whether the wrapper offers a way to stop a queued agent from joining the dispatching trace, and whether `session_id` defaults to laravel/ai's `conversationId` for conversational agents.

## Answer

Python v5's surface, translated to closures because PHP has no context managers or decorators. Facts from [Python SDK tracing surface](01-python-sdk-tracing-surface.md) §3–4. Two Laravel-only points (W8, W9) were confirmed by the user.

**W1. Facade.** `Lightit\Langfuse\Facades\Langfuse`, backed by one scoped tracer. Each method maps to its Python counterpart:

| PHP | Python |
|---|---|
| `observe` | `@observe` / `start_as_current_observation` |
| `startObservation` | `start_observation` |
| `propagateAttributes` | `propagate_attributes` |
| `updateCurrentObservation` | `update_current_span` / `update_current_generation` |
| `currentTraceId`, `currentObservationId` | `get_current_trace_id`, `get_current_observation_id` |
| `createTraceId(?string $seed)` | `create_trace_id`: first 16 bytes of sha256(seed) as hex |
| `setCurrentTraceAsPublic` | `set_current_trace_as_public` |
| `flush` | `flush` |

**W2. `observe`**

```php
Langfuse::observe(
    string $name,
    Closure $callback,          // receives the Observation, returns anything
    ObservationType|string $as = 'span',
    mixed $input = null,
    array $metadata = [],
    ?string $version = null,
    ?string $traceId = null,
    ?string $parentObservationId = null,
): mixed
```

- The observation is current while the closure runs, so `laravel/ai` calls and nested `observe` calls become its children. It ends when the closure returns.
- It returns the closure's return value.
- If the closure throws, the observation gets level ERROR and the exception message as status message, ends, and the exception is rethrown unchanged.
- An invalid type logs a warning and falls back to `span`.
- `traceId` and `parentObservationId` join an external trace (Python's `trace_context`).
- It never flushes.

**W3. Observation types.** A backed enum with Python's ten values: `span`, `generation`, `agent`, `tool`, `chain`, `retriever`, `evaluator`, `guardrail`, `embedding` and `event`. Only `generation` and `embedding` accept model, model parameters, usage, cost, completion start time and prompt. An `event` has zero duration.

**W4. The `Observation` object**
- `update(...)` takes the same named fields as `observe`, plus `output`, `level`, `statusMessage` and the generation fields.
- `startObservation(...)` / `observe(...)` create explicit children.
- `end()` closes it.
- `id` and `traceId` are readable.
- `update()` is a no-op when the trace is sampled out or tracing is disabled.

**W5. Content.**
- Explicit `input`/`output` passed by the developer are always sent, as in Python, where explicit values are always captured.
- The closure's return value becomes the output only when content capture is on. This is our stand-in for `@observe`'s auto-capture, kept off by default for PHI.
- Masking applies to all content ([Masking contract](08-masking-contract.md)).

**W6. `propagateAttributes`**

```php
Langfuse::propagateAttributes(
    Closure $callback,
    ?string $userId = null,
    ?string $sessionId = null,
    array $tags = [],
    array $metadata = [],
    ?string $version = null,
    ?string $traceName = null,
    ?string $environment = null,
): mixed
```

- Stamped on the current observation and on **every** observation started inside the closure.
- Nested calls merge metadata and union tags.
- Same wire keys and limits as Python: `user.id`, `session.id`, `langfuse.trace.tags`, `langfuse.trace.metadata.<k>` JSON-encoded (observation metadata goes as one JSON blob instead; see [lifecycle](10-export-and-runtime-lifecycle.md) E9), `langfuse.version`, `langfuse.trace.name`, `langfuse.environment`; strings up to 200 characters, environment matching `^(?!langfuse)[a-z0-9_-]+$` up to 40.
- Invalid values are dropped with a warning and never throw.
- The attributes are stored in Laravel `Context` (hidden), so they cross into queued agents along with the trace. In a middleware it wraps `$next($request)`.

**W7. Nothing is inferred.** No default `user_id` from the authenticated user, as in Python. The README shows a three-line middleware that propagates `auth()->id()`.

**W8 (Laravel-only, confirmed by the user).** `session_id` defaults to `laravel/ai`'s `conversationId` for conversational agents when nothing was propagated. It is stamped on the run's observations when the run ends, because the id is only known from the response. This makes approval resumptions (05 Q7) and multi-turn chats group as sessions with no code.

**W9 (Laravel-only, confirmed by the user).** No opt-out from a queued agent joining the dispatching trace in v1. Anyone who wants a separate trace can dispatch outside any open observation.

Not in v1: `release` per call (it's process-wide config, `LANGFUSE_RELEASE`), and `update_current_trace`, which is gone in Python v5.
