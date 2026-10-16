# Current export on self-hosted v4.59

Type: task
Status: resolved
Blocked by: 04

## Question

Does the package as it stands today land correctly in self-hosted Langfuse v4.59.0? Run the pilot against all three providers with an explicit `startTrace()`/`flush()` and check the result in Langfuse: traces and generations appear and nest, ids, timestamps and attributes are read correctly, usage and cost show up, prompt management fetches and links a prompt, and the `x-langfuse-ingestion-version: 4` header is honoured. Record every difference from Langfuse Cloud. These facts feed the trace shape, usage and lifecycle decisions.

## Answer

Verified against the local 4.59.0 without provider keys, using synthetic spans built with the package's own `Otel*` classes and a synthetic prompt. Real-provider runs aren't needed to settle any design decision any more. They moved to the [pilot acceptance plan](15-pilot-acceptance-plan.md) (#1, #5, #18), which runs once the keys are in the pilot's `.env`.

- **Export lands.** `POST /api/public/otel/v1/traces` with `x-langfuse-ingestion-version: 4` answers 200, and observations become readable through `/api/public/v2/observations` within seconds. The legacy read endpoints are rejected (`events_only`).
- **Encoding is read correctly.** Hex ids, a root without `parentSpanId`, nanosecond timestamps as decimal strings, and lowerCamelCase keys all parse. Nesting and the types AGENT, GENERATION, TOOL and SPAN render (the [ticket 06](06-trace-shape-in-langfuse.md) prototype).
- **Usage and cost.** `usage_details` as a JSON string is priced per key from the built-in model definitions, including `input_cache_read`. The agent observation carries no cost.
- **Prompt management works unchanged.**
  - `GET /api/public/v2/prompts/{name}?label=production` returns text and version, including folder names (`pilot/terse-assistant`, encoded by `rawurlencode`).
  - `LangfusePrompts::resolve` publishes name and version to `Context`, and a missing prompt falls back silently.
- **Prompt linking works.** A generation carrying `langfuse.observation.prompt.name` / `.version` is linked to the prompt (`promptId` set on read-back).
- **Propagated trace attributes** (`user.id`, `session.id`, `langfuse.trace.metadata.*`, `langfuse.version`) show on the trace.
- **No Cloud differences tested.** Cloud remains best-effort, per the map.
