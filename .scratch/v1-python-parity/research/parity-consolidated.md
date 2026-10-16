# Python SDK parity: consolidated gap list

Built from the five parity reports read against langfuse-python v5.0.2 and our `main` at de80d47:
- [generation content](python-generation-serialization.md)
- [API and config](parity-api-and-config.md)
- [wire and export](parity-wire-and-export.md)
- [observe and context](parity-observe-and-context.md)
- [prompt management](parity-prompt-management.md)

The rule: match Python exactly, except where PHP or Laravel makes it impossible. Every such exception is listed below with its reason.

## P0: breaks the app or corrupts data

| # | Gap | Source |
|---|---|---|
| 1 | `propagateAttributes(tags: ['ok', null])` throws `TypeError` into the app. | observe D11 |
| 2 | Invalid UTF-8 in input, name or status message drops the whole span. In metadata it becomes `null`. | wire P1.1 |
| 3 | No port of Python's EventSerializer, so values are encoded wrongly: NaN/Inf become `0`, ints above 2^53 lose precision, `DateTime` becomes a struct, exceptions become `{}`, enums become `0`. With a mask active, NaN makes the whole value fall back. | wire P1.2, observe |
| 4 | `service_tier` is never sent, so OpenAI flex and priority calls are priced at the standard tier. | generation |
| 5 | Prompt fetches ignore `langfuse.timeout` (20 s × 3 tries), so a cold cache during an outage blocks for about 60 s. The outage memo never works because the class isn't bound. | prompts |

## P1: visible in the UI next to a Python trace

| # | Gap | Source |
|---|---|---|
| 6 | Generation input: Python records exactly what was sent (Responses API: instructions + input items, plus `tools`, `tool_choice`, `text`, `reasoning`). Ours rebuilds the conversation in our own message shape and has no tool schemas. | generation |
| 7 | Model parameters: Python shows defaults (`temperature`, `max_tokens` "Infinity", `top_p`, penalties), uses `max_output_tokens` for the Responses API, and adds `service_tier`. Ours adds `max_steps`, `tool_choice` and raw provider options. | generation |
| 8 | Usage keys: Python's OpenAI integration sends `input_cached_tokens`, `output_reasoning_tokens` and `total`, with zeros kept. Ours sends `input_cache_read` and `output_reasoning`, with no `total` and zeros omitted. Cost comes out the same. | generation (decision 09) |
| 9 | Streamed OpenAI output is plain text; Python records the output items, the same as non-streamed. No `completion_start_time` on streams. | generation |
| 10 | Tool-call shape, metadata keys, the $0 `cost_details` on errors, and OpenRouter-reported cost all differ from Python's. | generation |
| 11 | Metadata that is a list or a plain string goes out as `metadata.0` / `metadata.masked`; Python sends one bare `langfuse.observation.metadata`. | wire |
| 12 | The markers are never sent: `langfuse.internal.as_root` for explicit trace ids, and `is_app_root` on roots. Queued-job continuations stay marker-free. | wire, observe C1 |
| 13 | Resource attributes `langfuse.environment` and `langfuse.release` are missing. Release has no fallback to the CI commit variables (`GITHUB_SHA` and nine others). | wire, API |
| 14 | Non-ASCII `userId` and `sessionId` are dropped; Python keeps them. | observe D9 |
| 15 | A closure that returns a Generator ends its observation before the body runs. A returned `StreamedResponse` isn't wrapped. | observe A8 |

## P2: API surface and config

| # | Gap | Source |
|---|---|---|
| 16 | Missing methods: `startAsCurrentObservation` (closure, `endOnExit`); `createEvent` on the facade and the observation; `Observation::observe` / `startAsCurrentObservation`; `getTraceUrl`; `authCheck`; `shutdown`. | API |
| 17 | `updateCurrentObservation` should split into `updateCurrentSpan` and `updateCurrentGeneration`, the latter re-stamping the type. Missing parameters across the API: `name`, `output`, `level`, `statusMessage`, `costDetails`, `usageDetails`, `completionStartTime`, per-call `captureOutput`. | API, observe |
| 18 | `currentTraceId()` and `currentObservationId()` return ghost ids when tracing is off; Python returns None. | API, observe |
| 19 | Config: no `LANGFUSE_BASE_URL` (Python reads it before `LANGFUSE_HOST`). `LANGFUSE_TRACING_ENABLED` parses `"0"` and empty differently. Missing `LANGFUSE_DEBUG`, additional headers, export path, compression and max batch bytes. | API, wire |
| 20 | Smaller: a mask returning `null` for a metadata key writes `"null"`; an empty exception message records `''` instead of the class; `observe(as: 'event')` is accepted; an explicit `level=DEFAULT` isn't sent; no 128-attribute cap; no `kind`; no `x-langfuse-public-key` header. | observe, wire |

## P3: prompt management

| # | Gap | Source |
|---|---|---|
| 21 | No `getPrompt()` returning `TextPrompt` / `ChatPrompt` objects (`isFallback`, config, labels, tags, `compile()` with Python's template parser); no version or label per call; chat prompts always fall back; blank prompt text is rejected. | prompts |
| 22 | Linking: no `prompt:` on the observation APIs or on `propagateAttributes`; fallbacks shouldn't link. The link sits in visible Context, so it ends up in every log record and job payload. | prompts |
| 23 | A failed background cache refresh is reported to the app's error tracker; a 404 doesn't evict the cached prompt. | prompts |
| 24 | Nice to have: per-call TTL, retries and timeout; throwing without a fallback; `createPrompt`, `updatePrompt`, `clearPromptCache`. | prompts |

## Justified differences (kept, documented)

- **PHP runtime:**
  - The export runs at the end of each unit of work, with a pause after a failure; Python has a background thread.
  - The safety net that ends open observations.
  - Closures instead of decorators and context managers.
  - The prompt cache is Laravel's shared cache plus `defer()`, instead of a process cache with refresh threads.
- **Encoding:** OTLP/JSON instead of protobuf.
- **Content capture off by default (PHI)**, instead of `LANGFUSE_OBSERVE_DECORATOR_IO_CAPTURE_ENABLED` defaulting on.
- **Invalid settings warn and use their default** where Python raises at client start: PHP has no process start to fail at, so raising would fail every request instead of one deploy.
- **Not applicable to `laravel/ai`:** media upload, multi-project routing, baggage and OTel provider hooks.
- **Needs an upstream `laravel/ai` change:** a streamed response's `service_tier` and its other response fields (Python's streamed-Responses metadata), and a streamed OpenRouter call's reported cost. A streamed call keeps the requested `service_tier` only.
- **Wire and config (closed #2, #3, #11, #12, #13, #19 and the wire parts of #20):**
  - `LANGFUSE_DEBUG` logs each span's name and ids and each export's status, never the attributes Python's debug line prints, since those carry content (PHI).
  - The attribute limit is applied once when the span is encoded rather than per write, so its warning can repeat if a span is encoded twice.
  - `LANGFUSE_OTEL_TRACES_EXPORT_PATH` is joined to the host with one slash; Python's f-string doubles a leading slash.
  - An empty `LANGFUSE_HOST` falls back to Langfuse Cloud; Python would use the empty string and fail every request.
  - Serializer: a plain object is its public properties (Python's `vars()` includes private ones), and an empty PHP array is `[]` where Python's empty dict is `{}`. A zero-offset `DateTime` is `Z` only in a UTC-named zone.
- **Public API and observe (session B, gaps 1, 14-18, 20 observe parts, 22 `prompt:`):**
  - A generator returned from `observe` that is never iterated ends at the end of the request or job with WARNING (E6). PHP runs no code when an unstarted generator is destroyed. A generator abandoned mid-way ends at once with its partial output, as Python's does.
  - A Symfony `StreamedResponse` has no body iterator, so its captured output is what its callback writes, read through an output buffer.
  - The exception class in a `startAsCurrentObservation` status message is PHP's (`RuntimeException: …` where Python writes `RuntimeError: …`). Both read back as level ERROR.
  - `updateCurrentObservation` stays as a deprecated alias next to `updateCurrentSpan`/`updateCurrentGeneration`. `startObservation` also keeps `promptName`/`promptVersion` next to `prompt`, for the agent listener.
  - Wrongly typed propagated values (`userId: 12345`, a `null` tag) are now dropped with a warning, as in Python. This replaces observe D10's coercion difference.
- **Generation content (gaps 4, 6–10):**
  - Inlined file bytes in a request body are replaced by `[<mime>, <n> bytes]`; Python uploads them as Langfuse media.
  - A step whose request is never sent over Laravel's HTTP client (`Agent::fake()`, or a gateway that bypasses it) keeps the rebuilt conversation as input and model parameters derived from the agent's options.
  - Anthropic, Gemini and other native APIs have no Python integration: their input is the native request body, their parameters and tool calls follow LangChain (`{name, args, id, type: "tool_call"}`), and a failure costs `{"total": 0}`.
  - `metadata.failed_over` stays on a generation laravel/ai failed over from; Python has no failover.
  - `completion_start_time` is the moment a streamed response's headers arrive, just ahead of its first event.

- **Aligned with Python after the merge (2026-10-16):** the environment is `LANGFUSE_TRACING_ENVIRONMENT` as given (no `APP_ENV` fallback); a missing key logs Python's start-up warning; the metadata limit reads `OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT` / `OTEL_ATTRIBUTE_COUNT_LIMIT`; `getTraceUrl()` throws when the lookup fails; `langfuse.prompts.enabled` is gone, and a missing key raises Python's "SDK is not correctly initialized"; the public API retries as Python's generated client does (so a prompt 5xx is tried 9 times); each export batch is retried as OpenTelemetry's OTLP HTTP exporter does, within `langfuse.timeout`.
- **Real OpenAI check (2026-10-16):** gpt-5-nano (plain and streamed) and an Azure gpt-4o-mini tool loop, read back from the local Langfuse, against Python's OpenAI integration run on the same response bodies through a mocked transport. Name, model parameters, input, usage and cost read back the same once two gaps were closed: a zero `input_cache_creation` is no longer sent, and reasoning items keep `encrypted_content`. What remains is not portable: Python's output items carry the `openai` library's unset model fields as nulls (`async_`, `caller`, `namespace`, …), which depend on that library's version. An OpenAI organization with Zero Data Retention rejects laravel/ai's `previous_response_id` on the second step; that failure is traced as Python would trace it (ERROR, zero cost).
- **Sibling tie-break removed (user, 2026-10-16):** Python ties siblings that start in the same millisecond too (30 of 30 instant-sibling traces with `langfuse==5.0.2`), so timestamps are now the real clock, as Python's, and an end is no longer clamped to its start.
- **Scope identity:** Langfuse 4.59 treats a scope named `langfuse-sdk*` as an official SDK: it stops copying `attributes.*` into metadata and, only for an SDK identified as Python ≥ 5 or JavaScript ≥ 6 (header `x-langfuse-sdk-name` or `telemetry.sdk.language`, plus the scope version), decodes per-key metadata the same way. Identical server processing therefore means presenting as the Python SDK, which the user chose (2026-10-16): scope `langfuse-sdk` 5.0.2 with the `public_key` scope attribute, `x-langfuse-sdk-name: python`, and Python's resource (`telemetry.sdk.*` of OpenTelemetry Python 1.45.1, `OTEL_SERVICE_NAME` / `OTEL_RESOURCE_ATTRIBUTES`, else `unknown_service:<binary>`). Every parity scenario now reads back identical, with no known differences left.

## Decisions taken by the user (2026-10-16)

- **Generation input:** the exact request body sent to the provider (credentials removed), as Python records the OpenAI kwargs. This includes tool schemas and, for OpenAI's stateful Responses mode, only what is new on each step. Supersedes the rebuilt-conversation input in ticket 06.
- **Usage keys:** Python's OpenAI-integration keys (`input`, `input_cached_tokens`, `output`, `output_reasoning_tokens`, `total`), with zeros kept. Supersedes ticket 09's canonical keys and its "omit zeros, no total" rule. Cache writes keep Langfuse's priced alias, since Python's OpenAI path has no write counter.
- **Generation name:** Python's (`OpenAI-generation` for OpenAI and Azure, and the equivalent provider-named generation elsewhere). Supersedes ticket 06's agent-class name. The agent observation keeps the agent class name.
- **Host:** 100% Python. Read `LANGFUSE_BASE_URL`, then `LANGFUSE_HOST`, then default to `https://cloud.langfuse.com`. Apps set the host explicitly.
