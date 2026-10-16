# Map: v1.0, Python SDK parity for laravel/ai

Labels: wayfinder:map

## Destination

A v1.0 spec, ready for `/to-spec`, that makes `lightit/laravel-langfuse` the drop-in equivalent of the Langfuse Python SDK for `laravel/ai`: install the package, set the environment, and every agent call shows up in Langfuse with full trace detail. An optional wrapper groups calls and propagates attributes. Tracing comes first; everything else is secondary.

## Notes

- Domain: Langfuse tracing over OTLP for `laravel/ai` 0.11. Vocabulary lives in [GLOSSARY.md](../../GLOSSARY.md).
- Every session consults the `grilling` and `domain-modeling` skills when working a HITL ticket.
- Parity target: the Langfuse Python SDK v5 tracing surface (auto-tracing, `observe`-style wrapping, `propagate_attributes`, `mask`, `sample_rate`, `tracing_enabled`, `flush`); see [Python SDK tracing surface](issues/01-python-sdk-tracing-surface.md). Prompt management stays as it is today. Where Python and Laravel idioms clash, prefer the Laravel idiom only if it keeps the Python behaviour.
- Compatibility contract: self-hosted Langfuse v4.x (production runs OSS v4.59.0 at langfuse.lightitlabs.com). Langfuse Cloud is best-effort.
- Validation happens first on a local pilot (Langfuse v4.59.0 under Docker Compose plus a throwaway Laravel 13 app) against OpenAI, Anthropic and Gemini, including Octane. Then lightranet replaces the code from Light-it-labs/lightranet PR #3004 with the package as the first real consumer.
- The pilot uses synthetic prompts only. Never real patient data, even locally, because content may carry PHI. `capture_content` stays off by default until compliance rules on it.
- The three OTLP quirks (lowerCamelCase keys, hex ids with no root `parentSpanId`, nanosecond timestamps as decimal strings) and `usage_details` as a JSON string are pinned by `tests/Unit/OtelEncodingTest.php`. Don't change them without a test.
- The repo has no remote. Nothing gets pushed and no GitHub repo is created without the user's explicit go-ahead. Research findings live in `research/` next to this map, not on pushed branches.
- Repo conventions: English only, `declare(strict_types=1)`, Pest, Conventional Commits, comments only for what code can't say.

## Decisions so far

<!-- the index: one line per closed ticket, enough to judge relevance, then zoom the link for the detail the ticket holds -->

- [laravel/ai invocation lifecycle](issues/02-laravel-ai-invocation-lifecycle.md): one `invocationId` per `prompt()`/`stream()` call, shared across failover attempts and tool-loop steps. Sub-agents get a new id with a parent link; queued agents start fresh in the worker. Events reach messages, tool calls, per-step usage and nesting, but not system instructions, tool definitions or time to first token. The current listener drops failed failover attempts, misses streams and collapses steps.
- [Provider usage normalization](issues/03-provider-usage-normalization.md): input buckets are disjoint for OpenAI, Anthropic and Gemini. OpenAI's `completionTokens` includes reasoning, so today's `usageDetails()` double-counts it. Cache writes (`cacheWriteInputTokens`) are dropped for OpenAI and Anthropic. Langfuse prices `input`, `input_cache_read`, `input_cache_creation`, `output` and `output_reasoning`, one key per token.
- [Python SDK tracing surface](issues/01-python-sdk-tracing-surface.md): the parity target is Python SDK v5, which requires self-hosted v4.59.0+, not v3. With no active span, every call opens its own trace; inside one, it nests. `propagate_attributes` replaces `update_current_trace`. `mask` turns a failure into a fully masked field. Sampling is per trace and deterministic from the trace id. Export is batched OTLP with the ingestion-version-4 header. (Metadata encoding was later revised by 14.)
- [Trace unit and nesting](issues/05-trace-unit-and-nesting.md): with no open trace, each top-level `prompt()`/`stream()` is its own trace, covering steps, tools and failover attempts. Inside an open trace it nests. No implicit per-request grouping. Sub-agents nest under their tool. Queued agents join the trace open at dispatch via `Context`. Approval resumptions start a new trace.
- [Local Langfuse and pilot app](issues/04-local-langfuse-and-pilot.md): Langfuse 4.59.0 runs from `docker/langfuse/compose.yml` with a bootstrapped `pilot` project. The pilot app in `../laravel-langfuse-pilot` has `pilot:prompt <provider>`. An export already lands end to end. v4 is `events_only`, so read back through `/api/public/v2/observations`. Provider keys are the human's to add.
- [Trace shape in Langfuse](issues/06-trace-shape-in-langfuse.md): one `agent` observation per invocation. Under it go one `generation` per step per failover attempt and `tool` siblings, with sub-agents nested under their tool. A failed attempt is kept at ERROR with `failed_over`. The system prompt goes in each generation's input, and tool definitions and attachment metadata go on the agent. Prototype on branch `prototype/trace-shape`.
- [Usage details mapping](issues/09-usage-details-mapping.md): per-step `input`, `input_cache_read`, `input_cache_creation`, `output` (reasoning subtracted except on Gemini) and `output_reasoning`. Zeros are omitted, and no `total` or `cost_details` is sent.
- [Wrapper API](issues/07-wrapper-api.md): `Langfuse::observe(name, closure, as:)`, `startObservation`, `propagateAttributes(closure, userId:, sessionId:, tags:, metadata:, version:, traceName:)` stamped on every child and carried in `Context`, and the ten Python observation types. Nothing is inferred, except that `session_id` defaults to `conversationId`.
- [Masking contract](issues/08-masking-contract.md): Python's `mask(data)` on input, output and metadata, configured as a class or a closure. It fails closed with the fallback string and never sees propagated attributes or sampled-out traces.
- [Export and runtime lifecycle](issues/10-export-and-runtime-lifecycle.md): export on observation end. The buffer drains at the end of each request, job or command, at 512 observations or every 5 s mid-run, or on `flush()`. By default the export is deferred until after the response, with an optional queue mode. A safety net ends open observations at WARNING. Sampling is deterministic by trace id. `LANGFUSE_TRACING_ENABLED` defaults to on.
- [Streaming generations](issues/11-streaming-generations.md): streams trace like `prompt()`, step by step from `StepCompleted`. No time to first token in v1 (needs `laravel/ai` upstream). An abandoned stream is ended by the safety net. A stream returned from `observe` keeps the wrapper open until it is consumed.
- [Pilot acceptance plan](issues/15-pilot-acceptance-plan.md): 20 scenarios run in the pilot against local 4.59.0 and read back through the v2 API. They cover providers, tools, sub-agents, failover, streams, the wrapper, queues, approvals, capture, mask, sampling, disabled tracing, Langfuse down, long jobs, Octane, prompts, queue export and a Python differential. All must pass before lightranet migrates.
- [lightranet migration path](issues/16-lightranet-migration-path.md): PR #3004 is unmerged, so no side-by-side phase. Delete the in-app copy, require the package, and wrap the two actions in `propagateAttributes` + `observe` without explicit input. `llm_usage_logs` stays. Flag: the PR defaults content capture to true for interview transcripts.
- Distribution (decided in chat, no ticket): a private repo `Light-it-labs/laravel-langfuse`, created only on the user's go-ahead (not yet). SemVer tags starting at `v1.0.0`, GitHub Actions running Pest and Larastan, and a Composer `vcs` repository install. The spec records the plan; nothing is pushed until then.
- [Current export on self-hosted](issues/13-current-export-on-self-hosted.md): on 4.59.0 the export lands, the encoding parses, cost is computed per key, prompt fetch works (folder names too) and generations link to prompts. Real-provider runs moved to the pilot acceptance plan.
- [Python tests as the parity oracle](issues/14-python-parity-test-oracle.md): the Python v5 unit and e2e tests, as a cited checklist, are our parity test list. Metadata goes per key, JSON-encoded, on observations and on the trace (the first choice, a JSON blob on observations, lost string types; see ticket 10 E9). Superseded on 2026-10-16: the SDK now presents as the Python SDK (`langfuse-sdk` scope, see the consolidated parity list), so metadata reads back exactly as Python's. A Pest e2e suite runs against `docker/langfuse`, plus a differential run against `langfuse==5.0.2`.
- Post-pilot hardening (in [ticket 10](issues/10-export-and-runtime-lifecycle.md) E11–E12): the sibling tie-break was later removed (2026-10-16), since Python ties the same way. Octane requests, tasks and ticks each use their own tracer. Held-open finished work ends at its real time, and a wrapper whose stream fails ends at ERROR.
- laravel/ai 1.x ([ticket 09](issues/09-usage-details-mapping.md) addendum): the SDK targets `laravel/ai ^1.2`, whose `TextUsage` makes usage mapping uniform across providers. The event lifecycle is unchanged from 0.11.2. lightranet upgrades from 0.11.0 as part of its migration.
- [Testing fake](issues/12-testing-fake.md): `Langfuse::fake()` swaps only the exporter, so listeners, capture, mask and sampling run for real. It records observations in their read-back shape and auto-flushes on assertions. It offers `assertTraced`, `assertNothingTraced`, `assertObservation`, `assertObservationCount` and the PHI guard `assertNoContentSent`, and is checked against the real read-back by the E2e suite.

## Not yet specified

- **Upstream asks to laravel/ai.** A first-chunk event or timestamp for time to first token, and Anthropic's cache-write TTL split. Neither blocks v1.

## Out of scope

- Model definitions sync command: self-hosted Langfuse ships the common model prices and missing ones get added by hand. Emitting usage keys that match those definitions is in scope, under the usage tickets.
- Scores and feedback (`create_score`): evaluation, not tracing.
- Multimodal and non-agent surfaces (embeddings, images, audio, transcription).
- The compliance decision on whether apps may send PHI to Langfuse: it isn't ours to make. The package only provides content capture and masking.
