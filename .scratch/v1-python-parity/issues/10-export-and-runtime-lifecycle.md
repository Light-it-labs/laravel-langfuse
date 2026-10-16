# Export and runtime lifecycle

Type: grilling
Status: resolved
Blocked by: 01, 05

## Question

How and when do traces leave the application? Decide queued job versus after-response versus synchronous export, and the behaviour on the `sync` queue connection and when no worker runs. Decide how state is isolated per HTTP request, per queue job and per Octane request (including concurrent ones), and how long-running jobs with many agent calls are handled. Decide where sampling and `tracing_enabled` are evaluated, and what `flush()` means. Keep parity with the Python SDK's batching semantics where Laravel allows it.

Also decide, from [Trace unit and nesting](05-trace-unit-and-nesting.md): a safety-net flush at request or job end for traces that never close, and how coroutine-concurrent runs in one Octane process are kept apart, given laravel/ai's process-static `ParentInvocation`.

## Answer

Python v5's semantics: export on observation end, in batches, off the caller's path, never throwing. They are mapped onto PHP's lifecycle, which has no background thread. Sources: [Python SDK tracing surface](01-python-sdk-tracing-surface.md) §6–8 and [laravel/ai invocation lifecycle](02-laravel-ai-invocation-lifecycle.md) §2e and §3.

**E1. What gets exported.** As in Python, an observation enters the export buffer when it **ends**, not when its trace ends. Traces therefore stream in across batches, and a long job shows progress.

**E2. When the buffer drains.** These replace the batch span processor's timer:
- **(a) End of each unit of work.** HTTP request (after the response is sent), queue job (`JobProcessed`/`JobFailed`), Artisan command (`terminating`) and Octane request (`RequestTerminated`).
- **(b) Inline, mid-run.** When the buffer reaches `flush_at` observations (default 512), or when an observation ends more than `flush_interval` seconds (default 5) after the last export. This covers long jobs.
- **(c) Explicitly,** through `Langfuse::flush()`.

The buffer is capped at 2048 observations. When it is full, the oldest is dropped with one warning per unit of work.

**E3. Transport (Laravel-only, confirmed by the user).** By default the export is an HTTP call made after the response is sent: Laravel's `defer()` on HTTP, and inline at the end of jobs and commands. This is the closest thing to Python's background thread: no user latency and no queue dependency. `LANGFUSE_EXPORT=queue` keeps today's `ExportTracesJob` for apps that prefer it. On the `sync` connection the queue mode exports inline.

**E4. Wire format and failure**
- OTLP/JSON with gzip, Basic auth, and the headers `x-langfuse-ingestion-version: 4`, `x-langfuse-sdk-name: laravel-langfuse` and `x-langfuse-sdk-version`.
- The timeout is `LANGFUSE_TIMEOUT` (default 5 s).
- A failed export is logged once and dropped, with no retry storm.

**E5. Isolation**
- The tracer is `scoped`, so each HTTP request, queue job and Octane request starts clean.
- The open-observation stack lives in the tracer.
- Cross-boundary state travels in hidden `Context`: trace id, parent observation id, sampling decision and propagated attributes. Context is what crosses into queued jobs.
- Octane runs one request per worker at a time. `Octane::concurrently` tasks run in separate task workers without our state, so agents inside them become their own traces (documented).
- Coroutine-concurrent runs in one process aren't supported. Neither is `laravel/ai`'s process-static `ParentInvocation`.

**E6. Safety net.** At the end of a unit of work, every observation still open is ended with level WARNING and the status message `"Not ended before the request finished"`, then flushed. Typical causes are an abandoned stream or a crash between events. This diverges from Python, which drops unended spans, because a PHP process won't live to end them later.

**E7. Sampling**
- `LANGFUSE_SAMPLE_RATE` (0–1, default 1) is evaluated once per trace, when its root opens, with OpenTelemetry's `TraceIdRatioBased` formula: keep iff the low 64 bits of the trace id are below `round(rate × 2^64)`.
- The decision travels with the trace, including through `Context` into queued jobs.
- A sampled-out trace records nothing: no masking, no serialization, no buffering.

**E8. `tracing_enabled`**
- `LANGFUSE_TRACING_ENABLED` (default true, as in Python) replaces `LANGFUSE_ENABLED`.
- Tracing is also off when the public or secret key is missing. That case logs nothing, because a warning on every request would be noise.
- When off, the tracer is a no-op. Listeners return immediately, `observe` just runs the closure, and prompt management works independently.
- With content capture off by default, installing the package and setting keys traces structure, usage and cost, but not content.

**E9. Environment and release**
- `langfuse.environment` comes from `LANGFUSE_TRACING_ENVIRONMENT`, falling back to `APP_ENV` when it's valid.
- `langfuse.release` comes from `LANGFUSE_RELEASE`.
- Both are stamped on every observation and on the resource.
- Metadata encoding was verified on 4.59.0 after the [oracle research](14-python-parity-test-oracle.md) flagged that the server's per-key decoding is gated to `langfuse-sdk` scopes:
  - **Observation metadata** goes per key, `langfuse.observation.metadata.<k>`, JSON-encoded, as in v5. *Revised during the Phase 2 merge:* the first choice, one JSON object in `langfuse.observation.metadata`, read back with Python's dotted keys, but the Python differential (ticket 14) showed Langfuse JSON-parses that object's string leaves, so `"42"` read back as `42`. Per key keeps strings as strings. Nested values read back as one object under their top-level key rather than dotted, a known difference in `tests/E2e/python/known_differences.json`.
  - **Propagated trace metadata** stays per key: `langfuse.trace.metadata.<k>`, JSON-encoded, as in v5. On 4.59.0 it reads back decoded (`"prod"` → `prod`, `5` → 5, objects as objects).
  - Raw unencoded strings are rejected as an option because they are lossy: `"5"` reads back as the number 5.
  - The instrumentation scope stays `lightit.laravel-langfuse`. The package never claims the `langfuse-sdk` scope, which would impersonate the official SDK. The cost is one extra read-back key, `attributes.langfuse.observation.type`, which the server copies for non-SDK scopes.
  - `OtelEncodingTest` pins all of this.

**E10. `flush()`** synchronously exports every ended, buffered observation. Open ones aren't exported. It is the call for tests and long-lived CLI loops.

**E11. Sibling ordering: removed on 2026-10-16.** Measured with `langfuse==5.0.2` against the local Langfuse: 30 of 30 traces with three instant siblings stored tied starts, read back in arbitrary order, because Langfuse keeps milliseconds (`DateTime64(3)`) and Python sends the real clock. Matching Python exactly, observations now start at the real time and end where they are told to, with no clamp. Events still end where they start, as Python's `create_event` does. Confirmed again on the pilot: a tool that answers in under 1 ms (a constant refund policy) tied with the next generation and read out of order, and the same trace built with the Python SDK did too. Langfuse breaks such ties by `span_id`. Real tools that do I/O take milliseconds, so this is rare in production; the user chose to keep Python's behaviour. The original decision, kept for the record:

**E11 (original). Sibling ordering (added after the pilot; a known difference from Python).** Langfuse stores times to the millisecond and breaks ties between siblings arbitrarily, so a sub-millisecond tool could read after the step that followed it.
- When a recording observation starts in the same millisecond as its latest sibling, or before its parent's start, the tracer moves the start to the next millisecond. It never moves more than 1 ms past the real time, so siblings started faster than one per millisecond may still tie.
- An end time never precedes its start.
- Explicit start times are left alone. Events take the same ordering and end where they start.
- The per-parent clock is dropped when the parent ends.
- Python never moves timestamps, so a differential comparison must tolerate up to 1 ms on start and end times.

**E12. Units of work under Octane (added after the code review).**
- `RequestTerminated`, `TaskTerminated` and `TickTerminated` all finish the unit's tracer, so `Octane::concurrently` tasks and ticks export their own traces.
- Listeners and the `Langfuse` manager resolve the tracer from the current container on every call. The dispatcher, or a manager built at boot by `Langfuse::mask()`, never pins the original application's tracer.

**E6 refinement (code review).**
- Finished work held open only so it can still be written to (W8's session stamping, a failed failover attempt) ends at the time it finished, with no WARNING.
- A wrapper whose returned stream fails ends at ERROR, because laravel/ai's `then()` reports only success.

**E13. Export pause (circuit breaker), added after measuring a hung Langfuse. A known difference from Python.**
- Without it, a Langfuse that hangs costs every unit of work the full timeout, because PHP has no background thread. Measured against a 30 s hang with the 5 s timeout: an Artisan command took +5.5 s, a queue job +5.3 s, and an Octane worker was blocked 5 s after each response. HTTP under FPM doesn't add user latency, because the response is sent before `terminating`.
- After a failed export (5xx, 429, 401/403, timeout or connection error), exports are skipped for `LANGFUSE_EXPORT_PAUSE_SECONDS` (default 30, 0 disables). The pause is shared through the cache so every process backs off, and kept in memory if the cache fails.
- Dropped batches are logged once per pause per process. A 400 or 413 blames the batch, not Langfuse, so it doesn't pause.
- The connect timeout is min(2 s, `LANGFUSE_TIMEOUT`), so a Langfuse refusing connections fails fast.
- Measured with the pause: against the same hang, the first command took 5.2 s and the next four 0.2 s each.
- Python keeps retrying from its background thread and never blocks later batches. Here a failure pauses the next ones on purpose.
