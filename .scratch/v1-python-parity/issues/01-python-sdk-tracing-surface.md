# Python SDK tracing surface

Type: research
Status: resolved
Blocked by:

## Question

What exactly does the Langfuse Python SDK (v3, OTEL-based) offer for tracing, and how does it behave? Cover auto-tracing integrations (`CallbackHandler`, `langfuse.openai`): do they open a trace when none is active and join the active one otherwise? Cover `@observe` and `start_as_current_observation` (nesting, observation types such as agent, tool, generation and span), `propagate_attributes` and `update_current_trace` (user_id, session_id, tags, metadata, version, release), `mask`, `sample_rate`, `tracing_enabled`, `environment`, `flush` and `shutdown`, and the batching and export lifecycle. The output is a parity checklist the wrapper, masking and lifecycle tickets can design against.

## Answer

The parity target is **Python SDK v5** (v5.0.1), not v3. v5 supports self-hosted Langfuse v4.59.0 or later, which is exactly our production server. v4 and v5 removed `update_current_trace`, `start_as_current_span` and `start_as_current_generation`, and trace-level input/output setters.

- **Auto-tracing:** the OpenAI drop-in and the LangChain `CallbackHandler` create their observation as a child of whatever OTel span is active. With no active span, every call or run starts its own trace. Errors mark the generation `ERROR` and are re-raised. These integrations always capture content.
- **Wrapping:** `@observe` and `start_as_current_observation(as_type=…)` make a span current so later calls nest under it. There are 10 observation types; only `generation` and `embedding` carry model, usage and cost.
- **Trace attributes:** `propagate_attributes(user_id, session_id, tags, trace_name, metadata, version, environment, prompt)` stamps the current span and every span started inside it. Langfuse v4 aggregates on observations, so each observation needs these attributes. Trace input/output come from the root observation. `release` is process-wide only.
- **`mask(data=…)`:** runs synchronously on the input, output and metadata of SDK observations. It does not run on propagated attributes. If it fails, the field becomes `"<fully masked due to failed mask function>"`.
- **`sample_rate`:** decided per trace, deterministically from the trace id, by OTel `TraceIdRatioBased`. Scores follow their trace's decision.
- **`tracing_enabled=false`:** turns tracing into a full no-op.
- **Export and lifecycle:** export goes through a `BatchSpanProcessor`: spans are queued when they end, sent in batches of 512 every 5 s, with a queue of 2048 (oldest dropped when full). Transport is OTLP/HTTP with gzip and `x-langfuse-ingestion-version: 4`. `flush()` force-exports ended spans, scores and media. `shutdown()` flushes and is registered with atexit.

The full findings with citations and a 24-row parity checklist are in [../research/python-sdk-tracing-surface.md](../research/python-sdk-tracing-surface.md).
