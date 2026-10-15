# Research: Langfuse Python SDK tracing surface

Answers [issues/01-python-sdk-tracing-surface.md](../issues/01-python-sdk-tracing-surface.md).

## Sources and version baseline

- **Code:** `langfuse/langfuse-python` at tag **`v5.0.1`** (released 2026-10-14; `HEAD` 4aa69a3 differs only in tests). Links below use `S = https://github.com/langfuse/langfuse-python/blob/v5.0.1/` plus a file path and line. For comparison I also read tags `v3.15.0` (last v3) and `v4.0.6`.
- **Docs:** pages under `https://langfuse.com/docs/...`, fetched 2026-10-15 and cited by URL.
- **OpenTelemetry defaults:** `open-telemetry/opentelemetry-python` `main`, files `opentelemetry-sdk/src/opentelemetry/sdk/trace/sampling.py` (`TraceIdRatioBased`) and `.../sdk/trace/export/__init__.py` (`BatchSpanProcessor` defaults).

**The ticket's premise is out of date, and the change helps us.** The ticket says "v3.x line", but the current line is **v5**. The v5 docs say Python SDK v5 "supports Langfuse Cloud or self-hosted Langfuse v4.59.0 or later" ([v4→v5 guide](https://langfuse.com/docs/observability/sdk/upgrade-path/python-v4-to-v5); [SDK overview](https://langfuse.com/docs/observability/sdk/overview): v5 "Uses only the v4 Public API"; v3 and v4 need server ≥3.63.0). That is exactly our production server (OSS v4.59.0). **The parity target should be Python SDK v5, not v3.** Below, v5 is the reference, and v3 or v4 behaviour is noted wherever it changed.

API changes across major versions that affect our design:

| Topic | v3 | v4 | v5 |
|---|---|---|---|
| Create observations | `start_span`, `start_as_current_span`, `start_generation`, `start_as_current_generation` (+ `start_observation`) | renamed to `start_observation(as_type=…)` / `start_as_current_observation(as_type=…)` | same as v4 |
| Trace attributes | `update_current_trace(name, user_id, session_id, version, input, output, metadata, tags, public)` writes `langfuse.trace.*` on one span (v3 `S`-equivalent: `lf-v3 langfuse/_client/client.py:1644`, `attributes.py create_trace_attributes`) | `update_current_trace` split into `propagate_attributes()`, `set_current_trace_io()` (deprecated) and `set_current_trace_as_public()`; `release` removed from the call | `set_current_trace_io`/`set_trace_io` removed; trace input/output **come from the root observation** |
| Default export filter | all non-blocked scopes | Langfuse spans + `gen_ai*` attrs + known LLM scopes | same, but `gen_ai.` prefix strictly required; `blocked_instrumentation_scopes` removed |
| Metadata on the wire | raw strings | propagated metadata coerced to `str` | **every metadata value JSON-encoded, strings included** (`"prod"` → `'"prod"'`) |
| Export transport | OTLP/HTTP | OTLP/HTTP | OTLP/HTTP, **gzip by default**, header `x-langfuse-ingestion-version: 4` |

Sources: [v3→v4 guide](https://langfuse.com/docs/observability/sdk/upgrade-path/python-v3-to-v4), [v4→v5 guide](https://langfuse.com/docs/observability/sdk/upgrade-path/python-v4-to-v5), `S langfuse/_client/span_processor.py:181-187` (headers), `S langfuse/_client/attributes.py:164-213` (metadata encoding).

---

## 1. Architecture in one paragraph

`Langfuse(...)` creates a per-public-key singleton `LangfuseResourceManager` (`S langfuse/_client/resource_manager.py:110-160`). If no global OpenTelemetry `TracerProvider` is registered yet, the manager creates one and registers it globally, with a `Resource` carrying `langfuse.environment` and `langfuse.release` and a `TraceIdRatioBased` sampler when `sample_rate < 1` (`_init_tracer_provider`, `resource_manager.py:612-653`). It then adds a `LangfuseSpanProcessor` (a `BatchSpanProcessor` subclass) that exports OTLP/HTTP to `{base_url}/api/public/otel/v1/traces` (`resource_manager.py:241-264`, `span_processor.py:128-227`). Every Langfuse "observation" is an OTel span from the tracer named `langfuse-sdk`. Its Langfuse semantics travel as `langfuse.*` attributes, defined in `LangfuseOtelSpanAttributes` (`S langfuse/_client/attributes.py:28-71`). Nesting comes from OTel context propagation (contextvars). `get_client()` returns that singleton from anywhere (`S langfuse/_client/get_client.py`).

---

## 2. Auto-tracing integrations: new trace or join the active one?

**Rule, for both integrations:** each LLM call or run creates its observation through `start_observation`. That calls `tracer.start_span(name)` with the **current OTel context** as parent (`S langfuse/_client/client.py:611-730`).
- If **no span is active**, the span is a root, so a **new trace starts for every call or run**.
- If a span **is active** (from `@observe`, `start_as_current_observation`, or any OTel span), the observation **joins that trace as a child**.
- An explicit `trace_id`/`parent_observation_id` (`trace_context`) overrides both. It builds a synthetic `NonRecordingSpan` parent with that id, marked sampled, and tags the new span `langfuse.internal.as_root=true` (`client.py:679-707`, `_create_remote_parent_span` `client.py:1654-1685`).

Docs agree. OpenAI: "This integration by default creates a single trace for each openai call", and calls wrapped in `@observe()`/`start_as_current_observation` are grouped under one trace ([OpenAI integration](https://langfuse.com/integrations/model-providers/openai-py)). LangChain: inside `@observe`/`start_as_current_observation` the handler "automatically inherits the current trace context"; without one "each invocation will end up on its own trace" ([LangChain integration](https://langfuse.com/integrations/frameworks/langchain)).

### `from langfuse.openai import openai`
- At import, `wrapt.wrap_function_wrapper` patches every OpenAI v1 method in `OPENAI_METHODS_V1` (`register_tracing`, `S langfuse/openai.py:1424-1442`). OpenAI SDK <1.0 support was dropped in v5.
- Each call runs `_wrap`/`_wrap_async` (`openai.py:1252-1337`), which does `get_client(public_key=…).start_observation(as_type="generation"` (or `"embedding"`)`, name, input, metadata, model_parameters, model, prompt, trace_context=…)`. The generation is **not made current**, so it is a leaf.
- Per-call Langfuse kwargs are removed before the OpenAI call: `name`, `metadata`, `langfuse_prompt`, `langfuse_public_key`, `trace_id`, `parent_observation_id` (`OpenAiArgsExtractor`, `openai.py:291-327`).
- `user_id`, `session_id` and `tags` kwargs are type-checked (`openai.py:529-541`) but are **not** extracted or forwarded to the observation in v5 code. The docs also suggest `metadata={"langfuse_session_id": …}`, but `openai.py` has no code that maps those keys, so they arrive as plain observation metadata. **Discrepancy:** the reliable path for trace attributes is `propagate_attributes` around the call.
- On success it calls `generation.update(model, output, usage_details, cost_details, model_parameters).end()`. On exception it calls `update(level="ERROR", status_message=str(ex), cost_details zeros).end()` and **re-raises** (`openai.py:1325-1336`).
- Streaming returns a wrapper that records `completion_start_time` on the first chunk and ends the generation when the stream is exhausted or closed (`LangfuseResponseGeneratorSync`, `openai.py:1447+`).
- Input and output are **always captured**. The integration has no capture toggle (grep for `capture` in `openai.py` finds nothing). The `mask` function applies because the data goes through `start_observation`/`update`.

### LangChain `CallbackHandler`
- Constructor is `CallbackHandler(*, public_key=None, trace_context=None)` (`S langfuse/langchain/CallbackHandler.py:118-166`). v3's `update_trace=` was removed in v4 and now raises `TypeError` (v3→v4 guide).
- **Root run** (`parent_run_id is None`, `on_chain_start` `CallbackHandler.py:524-623`): it reads `langfuse_user_id`, `langfuse_session_id`, `langfuse_trace_name` and `langfuse_tags` from the run `metadata`, merges in the LangChain `tags`, and treats the rest of the metadata as trace metadata (`_parse_langfuse_trace_attributes`, `:460-500`). It then **enters `propagate_attributes(...)` for the whole run**, and creates the observation with `client.start_observation(trace_context=…)`, so it joins the active span if there is one and starts a new trace otherwise.
- **Child runs** call `parent_observation.start_observation(...)`.
- **Every run's span is attached as the current OTel context** until the run ends (`_attach_observation` `:671-687`, `_detach_observation` `:689-716`). Anything instrumented inside a tool or chain, such as an OpenAI drop-in call, therefore nests under it.
- Type mapping (`_get_observation_type_from_serialized`, `:341-382`): tool→`tool`, retriever→`retriever`, llm/chat model→`generation`, chain→`agent` if the class path or name contains "agent", otherwise `chain`.
- `handler.last_trace_id` exposes the latest trace id. The docs warn it is unsafe when the handler is shared across concurrent work.

---

## 3. `@observe`, `start_as_current_observation`, `start_observation`

### Observation types
`ObservationTypeSpanLike = span | agent | tool | chain | retriever | evaluator | guardrail` and `ObservationTypeGenerationLike = generation | embedding`, plus `event` (`S langfuse/_client/constants.py:17-49`). Only generation-like types accept `model`, `model_parameters`, `usage_details`, `cost_details`, `completion_start_time` and `prompt` (`create_generation_attributes`, `attributes.py:112-160` vs `create_span_attributes` `:87-110`). An `event` is zero-duration: it starts and ends at the same `time_ns()` (`create_event`, `span.py:1392-1444`). The type travels as `langfuse.observation.type`, which is set first so it is never evicted (`span.py:311-316`). The docs give a one-line meaning per type ([observation types](https://langfuse.com/docs/observability/features/observation-types)): agent decides flow, tool is a single action, chain links steps, retriever is a read-only lookup, evaluator assesses outputs, guardrail protects against malicious content, embedding is an embedding call.

### `start_as_current_observation(*, name, as_type="span", trace_context=None, input, output, metadata, version, level, status_message, [generation fields], end_on_exit=True)`
- A context manager that makes the span **current** (`tracer.start_as_current_span`), so everything created inside nests under it. It ends the span on exit by default (`client.py:960-1183`, `_start_as_current_otel_span_with_processed_media` `:1292-1362`).
- When the span is recording, it also puts `langfuse_trace_id` into OTel baggage. That is the "app-root claim" the processor uses to decide which span is the trace's application root (`client.py:1318-1322`, `span_processor.py:319-345`).
- Exceptions inside the block are recorded by OTel's default `start_as_current_span` behaviour, which records the exception and sets status ERROR. The Langfuse `level` is not set automatically here; `@observe` does set it (below).

### `start_observation(...)`
- Same arguments. It does **not** change the current context, and the caller must call `.end()`.
- Its parent is whatever span is active at creation time (`client.py:611-730`).
- `span.start_observation(...)` / `span.start_as_current_observation(...)` create explicit children of that span (`span.py:1068-1180`, `use_span(self._otel_span)`).
- The docs warn that children of a non-current observation must be created on the returned object ([instrumentation](https://langfuse.com/docs/observability/sdk/instrumentation)).

### Updating
- `obs.update(...)` (`span.py:811-915`), and `langfuse.update_current_span(...)` / `update_current_generation(...)`, which act on the active span (`client.py:1376-1532`).
- `update()` is a no-op on non-recording spans, which covers sampled-out spans and disabled tracing.
- `level="ERROR"` also sets the OTel span status to ERROR (`_set_otel_span_status_if_error`, `span.py:789-809`).

### `@observe(name=None, as_type=None, capture_input=None, capture_output=None, transform_to_string=None)`
- Defined in `S langfuse/_client/observe.py:84-246`.
- Wraps sync and async functions, generators and async generators. It calls `start_as_current_observation(name=name or func.__name__, as_type=as_type or "span", input=…, end_on_exit=False)`, so nested decorated or integrated calls become children (`observe.py:254-345`, `347-437`).
- Input is `{"args": args (minus self/cls), "kwargs": kwargs}` (`_get_input_from_func_args`).
- Output is the return value. A returned generator is wrapped, and the span ends only after it is exhausted, with chunks joined into a string or a list, or passed through `transform_to_string`.
- On exception it calls `update(level="ERROR", status_message=str(e))` and re-raises.
- An invalid `as_type` logs a warning and falls back to `span` (`observe.py:195-202`).
- Reserved kwargs that are popped and not passed to the function: `langfuse_trace_id`, `langfuse_parent_observation_id`, `langfuse_public_key`.
- **It never flushes.**

### Trace and observation ids
- Trace ids are 32 lowercase hex characters; observation ids are 16. Arbitrary observation ids cannot be set.
- `Langfuse.create_trace_id(seed=…)` = `sha256(seed)[:16].hex()`, which is deterministic. Without a seed it is random (`client.py:1746-1792`).
- `get_current_trace_id()` and `get_current_observation_id()` read the active span.

---

## 4. Trace-level attributes: `propagate_attributes` (v4+) and the late `update_current_trace` (v3)

`propagate_attributes(*, user_id, session_id, metadata, version, tags, trace_name, environment, prompt, as_baggage=False)` is a **module-level** context manager (`S langfuse/_client/propagation.py:116-319`, implementation in `_propagate_attributes` `:321-428`).

**Mechanics:**
1. On entry it writes each attribute onto the **currently active span**, if that span is recording.
2. It stores the attributes in the OTel context under `langfuse.propagated.<key>` (`_set_propagated_attribute`, `:566-631`).
3. `LangfuseSpanProcessor.on_start` reads them back for **every span started inside the context**, on any tracer, so third-party OTel spans are included, and stamps them onto the span (`span_processor.py:229-266`, `_get_propagated_attributes_from_context` `propagation.py:482-563`).
4. Spans created **before** entering the context are not updated retroactively.

**Wire mapping** (`_get_propagated_span_key`, `propagation.py:777-795`):

| Argument | OTel attribute | Notes |
|---|---|---|
| `user_id` | `user.id` | string ≤200 chars, US-ASCII |
| `session_id` | `session.id` | string ≤200 chars, US-ASCII |
| `tags` | `langfuse.trace.tags` (string array) | nested contexts **union** tags |
| `trace_name` | `langfuse.trace.name` | ≤200 |
| `metadata` | `langfuse.trace.metadata.<key>` | each value JSON-encoded, then ≤200 chars; nested contexts **merge** dicts; `None` values dropped |
| `version` | `langfuse.version` | ≤200 |
| `environment` | `langfuse.environment` | `^(?!langfuse)[a-z0-9_-]+$`, ≤40; **wins over** the client default |
| `prompt` | `langfuse.observation.prompt.name` / `.version` | only for generations (server side); an explicit `prompt=` on the observation wins (`span_processor.py:233-245`) |
| `as_baggage=True` | also W3C baggage `langfuse_<key>` | values go into **all** outbound HTTP headers (security warning in docstring) |

- **Validation never raises.** Invalid values are dropped with a warning (`_validate_propagated_value`, `:633-661`; `_validate_environment_value`, `:686-713`).
- **`release` is not propagatable.** It is process-wide (§6).

**Why the values go to every child observation.** The source docstring says: "Langfuse aggregation queries (e.g., total cost by user_id, filtering by session_id) only include observations that have the attribute set. If you call `propagate_attributes` late in your workflow, earlier spans won't be included in aggregations for that attribute." (`propagation.py:140-148`). The v3→v4 guide says the same: correlating attributes "now propagate to every observation, not only the trace". Langfuse v4 is observation-centric, so a trace is effectively the aggregate of its observations, and an observation without `user.id` is invisible to per-user cost views.

**`update_current_trace` / `span.update_trace`.**
- These existed only in v3. They wrote `langfuse.trace.{name,input,output,tags,public,metadata.*}`, `user.id`, `session.id`, `langfuse.version` and `langfuse.release` onto **the single current span**, with no propagation (v3 `attributes.py create_trace_attributes`).
- v4 split them: `propagate_attributes()` for name, user, session, version, metadata, tags and environment; `set_current_trace_io()` (deprecated); and `set_current_trace_as_public()`.
- v5 removed `set_current_trace_io`/`set_trace_io`. "Trace input/output mirror whatever you set on the root observation" ([instrumentation](https://langfuse.com/docs/observability/sdk/instrumentation)).
- What remains of trace-level API is `set_current_trace_as_public()` / `span.set_trace_as_public()` → `langfuse.trace.public=true` (`client.py:1534`, `span.py:425-447`).

**Root marking.** The processor marks the first exported span whose parent is not exported with `langfuse.internal.is_app_root=true` (`_mark_app_root_candidate`, `span_processor.py:319-345`; eligibility in `span_filter.py:111-119`). Spans that join an explicit `trace_context` get `langfuse.internal.as_root=true` (`client.py:693`, `:1286`).

---

## 5. `mask`

There are two hooks:

**`mask` (legacy, but it is the one that matches our "Masking" concept)**
- Signature: `MaskFunction.__call__(self, *, data: Any, **kwargs) -> Any`, which must return JSON-serializable data (`S langfuse/types.py:59-69`).
- **Applied to:** `input`, `output` and `metadata` of every observation written through SDK APIs, on creation and on every `update()`. This covers `@observe`, the OpenAI drop-in and the LangChain handler, because all three go through `start_observation`/`update`.
  - Media references are extracted first, then `mask(data=…)` runs (`_process_media_and_apply_mask` → `_mask_attribute`, `span.py:691-756`; call sites `span.py:346-355`, `:850-870`).
  - It is called once per non-`None` field, synchronously, on the caller's thread.
  - It is **not called** for spans that are not recording, i.e. sampled out or disabled (`span.py:346`, `:850`).
- **Not applied to:** propagated attributes (`user_id`, `session_id`, `tags`, trace metadata, `trace_name`), `name`, `model`, `model_parameters`, `usage_details`, `cost_details`, or third-party OTel spans. There is no mask call in `propagation.py`; one v5 changelog entry mentions masking propagated metadata, but no such code is present at `v5.0.1`. The docs agree that the legacy mask "does not inspect final raw OpenTelemetry span attributes from third-party instrumentations" ([masking](https://langfuse.com/docs/observability/features/masking)).
- **Failure behaviour: fail closed.**
  - If `mask` raises, the SDK logs an error and replaces the whole field with `"<fully masked due to failed mask function>"` (`MASK_FALLBACK_VALUE`, `constants.py:14`).
  - For non-empty dict metadata it replaces each key's value with that string (`span.py:718-756`).
  - The application call is never interrupted.

**`mask_otel_spans` (export stage; the docs now recommend it for new setups)**
- Signature: `mask_otel_spans(*, params: MaskOtelSpansParams) -> Optional[MaskOtelSpansResult]`.
- It receives one export batch of raw span attributes, after filtering and media handling, and returns sparse `OtelSpanPatch(delete_attributes, set_attributes)` per span. It cannot change names, ids, parents or resources.
- It usually runs on the BSP worker thread, and on the caller thread during `flush()`/shutdown (`client.py` constructor docstring; `LangfuseTransformingSpanExporter`, `S langfuse/_client/span_exporter.py:95-140`, `:307-509`).
- **Failure: if the hook raises or returns an invalid result, the whole export batch is dropped.** An invalid single patch drops only that span, and an invalid attribute value drops only that attribute.

---

## 6. Process-wide configuration

| Setting | Argument / env | Behaviour (source) |
|---|---|---|
| `tracing_enabled` | `tracing_enabled=True` / `LANGFUSE_TRACING_ENABLED` (anything but `"false"` = on) | When off, the client uses `NoOpTracer`: observations are non-recording, `update()`/`mask` are skipped, no span processor is registered, nothing is exported. Prompt/API clients still work (`client.py:347-353`, `:413-417`; `resource_manager.py:236`). Missing public or secret key also gives `NoOpTracer` plus a warning; it never raises (`client.py:365-381`). |
| `environment` | `environment=` / `LANGFUSE_TRACING_ENVIRONMENT`; server default `"default"` | Set as a `Resource` attribute (only when Langfuse creates the provider) **and** as `langfuse.environment` on every SDK observation. A value already on the span from `propagate_attributes` or baggage wins (`resource_manager.py:619-628`; `span.py:324-335`). Format: lowercase alnum, `-`, `_`, not starting with `langfuse` (`environment_variables.py`). Experiments force `sdk-experiment` (`propagation.py:556-561`). |
| `release` | `release=` / `LANGFUSE_RELEASE` / CI commit envs (`GITHUB_SHA`, `CI_COMMIT_SHA`, … in `_utils/environment.py`) | `langfuse.release` as a resource attribute and on every SDK observation (`span.py:337-343`). Not request-scoped. |
| `version` | per observation `version=` or `propagate_attributes(version=)` | `langfuse.version`, intended for independently versioned parts such as agents (`propagation.py` docstring). |
| `sample_rate` | `sample_rate=` / `LANGFUSE_SAMPLE_RATE`, must be 0..1 or `ValueError` (`client.py:338-343`) | See §7. |
| `flush_at`, `flush_interval` | `LANGFUSE_FLUSH_AT`, `LANGFUSE_FLUSH_INTERVAL` | BSP batch size and schedule delay (§8). |
| `timeout` | `LANGFUSE_TIMEOUT`, default 5 s | API timeout **and** span export timeout (`span_processor.py:220-227`). |
| `should_export_span` | callable | Replaces the default filter: Langfuse spans, any `gen_ai.*` attribute, or a known LLM instrumentation scope (`span_filter.py:104-108`). Spans from other Langfuse projects are always dropped (`span_processor.py:268-288`). |
| `otel_compression` | `LANGFUSE_OTEL_COMPRESSION`, then `OTEL_EXPORTER_OTLP_*_COMPRESSION`, default gzip | `span_processor.py:76-125`. |
| `LANGFUSE_OBSERVE_DECORATOR_IO_CAPTURE_ENABLED` | default `True` | Global default for `@observe` capture (§9). |

---

## 7. `sample_rate`: where it is decided and whether it is deterministic

- **Where:** in the OTel sampler, at span start. `_init_tracer_provider` sets `TracerProvider(sampler=TraceIdRatioBased(sample_rate))` when `sample_rate < 1`; otherwise it sets no sampler, which means the SDK default `ParentBased(ALWAYS_ON)` (`resource_manager.py:635-642`).
- **Deterministic by trace id: yes.** `TraceIdRatioBased.should_sample` keeps a span iff `trace_id & (2^64-1) < round(rate * 2^64)` (OTel `sampling.py`, class `TraceIdRatioBased`).
  - The sampler is used directly, not wrapped in `ParentBased`, so **every span in a trace gets the same decision** from the same trace id.
  - The same holds across processes that share the rate.
  - Sampled-out spans are non-recording, so masking, media handling and attribute writes are skipped, and the BSP drops them at `on_end` because the trace flag is not sampled.
- **Scores follow the trace:** `add_score_task` re-runs the trace-id sampler and drops scores for sampled-out traces. Exceptions are session or dataset-run scores with no trace id, and the case where the provider's sampler is not a `TraceIdRatioBased` (`resource_manager.py:482-531`).
- **Caveat:** if a global `TracerProvider` already exists, or one is passed via `tracer_provider=`, **`sample_rate` is silently ignored** and that provider's sampler decides (`resource_manager.py:644-651`).
- Docs: "Sampling is handled client-side", per trace, and "If a trace is not sampled, none of its observations or associated scores will be sent" ([sampling](https://langfuse.com/docs/observability/features/sampling)). The docs do not state the trace-id determinism; the source shows it.

---

## 8. Batching, export lifecycle, `flush`, `shutdown`

- **Processor:** `LangfuseSpanProcessor(BatchSpanProcessor)` (`span_processor.py:128-227`). A span is queued **only when it ends** (`on_end`), after the project and export filters.
  - `max_export_batch_size = flush_at`. If unset, the OTel default is `OTEL_BSP_MAX_EXPORT_BATCH_SIZE`, i.e. **512**.
  - `schedule_delay = flush_interval × 1000`. If unset, the default is `OTEL_BSP_SCHEDULE_DELAY`, i.e. **5000 ms**.
  - `export_timeout = timeout × 1000` (5 s by default via `LANGFUSE_TIMEOUT`).
  - `max_queue_size` comes from OTel: **2048**, not exposed by Langfuse (OTel `export/__init__.py` `_DEFAULT_*`).
  - The background worker wakes when the queue reaches the batch size or the delay elapses, and exports in batches.
  - When the queue is full, the oldest span is dropped with a warning ("Queue full, dropping …").
  - The BSP re-initialises itself after `fork()`.
- **Exporter:** OTel `OTLPSpanExporter` (HTTP, **protobuf**) to `{base_url}/api/public/otel/v1/traces`. The path can be overridden with `LANGFUSE_OTEL_TRACES_EXPORT_PATH`.
  - Headers: `Authorization: Basic base64(pk:sk)`, `x-langfuse-sdk-name: python`, `x-langfuse-sdk-version`, `x-langfuse-public-key`, `x-langfuse-ingestion-version: 4`.
  - Body is gzip by default, with a 64 MiB request cap (`LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES`) (`span_processor.py:175-206`).
  - The v5 docstring says `x-langfuse-ingestion-version=4` enables "real time processing of exported spans" on Langfuse v4 (`client.py` docstring, `span_exporter` arg).
- **Attribute budget:** v5 never lets OTel evict earlier attributes when the span attribute limit (`OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT`, default 128) is hit. Excess new metadata keys are dropped first, and slots are reserved for later input, output and model writes (`span.py:116-249`).
- **`flush()`** (`client.py:2196-2226` → `resource_manager.py:589-600`) does three things:
  1. `tracer_provider.force_flush()`, a blocking export of all ended, queued spans.
  2. `score_queue.join()`.
  3. `media_upload_queue.join()`.
  - It guarantees delivery to the API, not readability: ingestion lags 15–30 s (docstring).
  - Spans that have not ended are **not** flushed.
- **`shutdown()`** (`client.py:2228-2251` → `resource_manager.py:602-609`) marks the client shut down, unregisters its atexit hook, runs `flush()`, then stops and joins the media and score threads. It is **registered with `atexit`** at init (`resource_manager.py:278`).
- **Docs guidance:** long-running apps need nothing. Short-lived apps must `flush()` or `shutdown()` before exit ([OpenAI integration](https://langfuse.com/integrations/model-providers/openai-py), [LangChain integration](https://langfuse.com/integrations/frameworks/langchain)). "SDK errors are caught and logged" and requests are async, so it "adds almost no latency" ([SDK overview](https://langfuse.com/docs/observability/sdk/overview)).
- **Other background workers:** media uploads (`LANGFUSE_MEDIA_UPLOAD_THREAD_COUNT`, default 1) and a score consumer that batches `POST /api/public/scores` (`resource_manager.py:367-389`).

---

## 9. Input/output capture control

- **`@observe` only:** per decorator `capture_input=False` / `capture_output=False`. The global default comes from `LANGFUSE_OBSERVE_DECORATOR_IO_CAPTURE_ENABLED` (default `True`; `"false"`/`"0"` disables) (`observe.py:204-216`; [instrumentation](https://langfuse.com/docs/observability/sdk/instrumentation)).
- **Manual API:** content is captured only if you pass `input=`/`output=`.
- **OpenAI drop-in and LangChain handler:** **always capture** prompts and completions. They have no switch. The only levers are `mask`/`mask_otel_spans`, `tracing_enabled`, or `should_export_span`.
- **Python has no equivalent of our planned "content capture off by default".** It is an intentional deviation, which the map already decides for PHI reasons.

---

## Parity checklist

| # | Feature | Python v5 behaviour (one line) | What a PHP / Laravel equivalent needs |
|---|---|---|---|
| 1 | Auto-tracing of LLM calls | OpenAI drop-in / LangChain handler create a generation per call: child of the active span if any, else a new trace per call | Hook `laravel/ai` invocation events; with no active wrapper, each agent call is its own trace; inside the wrapper, it joins as a child. Needs an explicit "current observation" stack because PHP has no OTel context. |
| 2 | Integration errors | Generation gets `level=ERROR`, `status_message`, ends, exception re-raised | Same: mark ERROR on failure/exception, never swallow or alter the app's exception. |
| 3 | Streaming | Generation ends when the stream is consumed/closed; `completion_start_time` = first chunk | End on stream completion; record first-chunk time. |
| 4 | Framework run nesting | LangChain makes each run's span current, so tool/LLM calls nest; types chain/agent/tool/retriever/generation | Map agent → `agent`, tool call → `tool`, model call → `generation`; nested agents nest. |
| 5 | Wrapper (`@observe` / `start_as_current_observation`) | Context-managed span, current while the block runs, ends on exit, error → `ERROR` + re-raise, no flush | Closure-based wrapper (e.g. `Langfuse::observe(name, fn, as: 'agent')`) with try/finally push/pop on a scoped context stack. Must be Octane-safe (per-request state) and must handle queued jobs (pass trace id across). |
| 6 | `start_observation` (manual) | Not current, caller ends it, parent = active span at creation | Optional; lower priority than the wrapper. |
| 7 | Observation types | span, generation, agent, tool, chain, retriever, evaluator, guardrail, embedding, event; only generation/embedding carry model/usage/cost; event is zero-duration | Enum with the same 10 values emitted as `langfuse.observation.type`; generation fields only on generation/embedding. |
| 8 | `propagate_attributes` | user_id → `user.id`, session_id → `session.id`, tags, trace_name, metadata (`langfuse.trace.metadata.*`, JSON-encoded), version, environment, prompt; stamped on the current span **and every span started inside**; nested scopes merge metadata / union tags; ≤200 chars; invalid values dropped with a warning, never thrown | Wrapper accepts these and stamps them on **every** observation created inside (not only the root) so v4 aggregations work. Same keys, limits, merge rules and drop-with-warning. |
| 9 | `update_current_trace` | Gone since v4 (v3 wrote trace attrs on one span); trace I/O = root observation I/O (v5); only `set_trace_as_public` remains | Don't build `updateTrace`. Put trace input/output on the root observation. A public flag is optional. |
| 10 | `mask` | `fn(data)` on input/output/metadata of SDK observations (creation and every update), sync; not on propagated attrs, model or usage; on exception → field = `"<fully masked due to failed mask function>"` (per key for dict metadata), call never fails | Config callable/class applied to content only (input/output/metadata), skipped when not sampled or disabled; on exception, replace with the same fallback string and log. Decide in the masking ticket whether metadata and propagated values are also masked (Python: metadata yes, propagated no). |
| 11 | `mask_otel_spans` | Export-stage patch hook on raw attributes; failure drops the whole batch | Optional. Possibly an export-time last line of defence (fail closed), useful for PHI. |
| 12 | `sample_rate` | Per trace, deterministic: keep iff low 64 bits of trace id < rate·2⁶⁴; all spans and scores of a trace share the decision; ignored if an external provider exists | Decide once per trace from the trace id with the same formula, so a PHP trace and a Python trace with the same id agree. Sampled-out → record nothing (skip masking and serialization). |
| 13 | `tracing_enabled` | `LANGFUSE_TRACING_ENABLED=false` → no-op tracer, nothing recorded or exported, prompts still work; missing keys → disabled + warning, no exception | `LANGFUSE_TRACING_ENABLED` env/config → full no-op; missing credentials → disabled with one warning, never throws. |
| 14 | `environment` | Client default `LANGFUSE_TRACING_ENVIRONMENT` → `langfuse.environment` on every observation; request-scoped override via propagate; regex `^(?!langfuse)[a-z0-9_-]+$`, ≤40 | Default from config (could fall back to `APP_ENV` lowercased if valid); per-wrapper override; same validation. |
| 15 | `release` | `LANGFUSE_RELEASE` or CI commit env → `langfuse.release` on every observation and resource; not request-scoped | Config/env `LANGFUSE_RELEASE`; emit on every observation (or resource). |
| 16 | `version` | Per-observation or propagated `langfuse.version` | Wrapper option, propagated to children. |
| 17 | Batching | BSP: export on span end, batch 512 (`flush_at`), every 5 s (`flush_interval`), queue 2048 drop-oldest, 5 s export timeout | No background thread in PHP: buffer per request/job and export at terminate (FPM), per request or interval (Octane), via queue (`ExportTracesJob`). Map `flush_at`/`flush_interval` onto what fits (e.g. max spans per OTLP request). Bound the buffer. |
| 18 | `flush()` / `shutdown()` | `flush` = force-export ended spans + scores + media (blocking); `shutdown` = flush + stop threads; `atexit` hook | `Langfuse::flush()` for CLI/tests; auto-flush in `app()->terminating()` / Octane `RequestTerminated` / after each queued job. Unended observations are not sent. |
| 19 | Transport | OTLP/HTTP protobuf, gzip, Basic auth, `x-langfuse-ingestion-version: 4`, `x-langfuse-sdk-*` headers | We send OTLP JSON. Add `x-langfuse-ingestion-version: 4` (real-time ingestion on v4.59) and SDK name/version headers; gzip optional. Validate against v4.59.0 (ticket 13). |
| 20 | Metadata encoding | v5 JSON-encodes every metadata value (strings too) per key; v5 needs server ≥ v4.59.0 | Match v5 encoding (`langfuse.observation.metadata.<k>` = JSON) since our server is v4.59.0. Pin in `OtelEncodingTest`. |
| 21 | Content capture | `@observe` capture toggles; integrations always capture | We default content capture **off** (map decision, PHI); keep a per-wrapper override like `capture_input`/`capture_output`. |
| 22 | Ids | `create_trace_id(seed)` = sha256(seed)[:16] hex; `trace_context` joins a given trace (`as_root`); current trace/observation id getters | `Langfuse::currentTraceId()`; accept an external trace id in the wrapper; seed hashing for correlation (e.g. request id). |
| 23 | Export filter | Only Langfuse / `gen_ai.*` / known LLM scopes exported | N/A (we emit only our own spans). |
| 24 | Fault tolerance | SDK errors are logged, never break the app | Every tracing path in try/catch → log; never throw into `laravel/ai`. |

## Open points for downstream tickets

- **Wrapper and trace unit (05, 07):** Python sets no trace boundary of its own. With no active span, every call is a separate trace. That is the auto-tracing default to copy, and the wrapper is what groups calls.
- **Masking contract (08):** decide whether to copy Python exactly (content and metadata, not propagated attributes; fallback string) or also offer an export-stage hook.
- **Export and runtime lifecycle (10):** PHP needs per-request or per-job flushing, a bounded buffer and Octane isolation. Python's numbers (512 / 5 s / 2048 / 5 s timeout) are reference defaults, not requirements.
- **Trace shape (06, 13):** check on v4.59.0 how the server treats the absence of `langfuse.internal.is_app_root` on our root span, and confirm that trace input/output come from the root observation.
