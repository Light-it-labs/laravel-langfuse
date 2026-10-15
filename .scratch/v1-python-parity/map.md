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
- [Python SDK tracing surface](issues/01-python-sdk-tracing-surface.md): the parity target is Python SDK v5, which requires self-hosted v4.59.0+, not v3. With no active span, every call opens its own trace; inside one, it nests. `propagate_attributes` replaces `update_current_trace`. `mask` turns a failure into a fully masked field. Sampling is per trace and deterministic from the trace id. Export is batched OTLP with the ingestion-version-4 header.
- [Trace unit and nesting](issues/05-trace-unit-and-nesting.md): with no open trace, each top-level `prompt()`/`stream()` is its own trace, covering steps, tools and failover attempts. Inside an open trace it nests. No implicit per-request grouping. Sub-agents nest under their tool. Queued agents join the trace open at dispatch via `Context`. Approval resumptions start a new trace.
- [Local Langfuse and pilot app](issues/04-local-langfuse-and-pilot.md): Langfuse 4.59.0 runs from `docker/langfuse/compose.yml` with a bootstrapped `pilot` project. The pilot app in `../laravel-langfuse-pilot` has `pilot:prompt <provider>`. An export already lands end to end. v4 is `events_only`, so read back through `/api/public/v2/observations`. Provider keys are the human's to add.

## Not yet specified

- **Acceptance plan for the pilot.** The checklist of scenarios the pilot must pass before lightranet adopts the package (providers, streaming, failover, tools, queued agents, Octane concurrency, prompt linking, masking). Sharpens once the trace shape and the wrapper API are decided.
- **lightranet migration path.** How lightranet swaps PR #3004's code for the package: which call sites change, what happens to its `llm_usage_logs`, and whether both can run side by side during the switch.
- **Sampling semantics.** Whether sampling is decided per trace and deterministic from the trace id, and how it interacts with the wrapper and with nested agents. Probably settles inside the export/lifecycle decision; it graduates if it doesn't.
- **Distribution and versioning.** The private repo under Light-it-labs, tagging, CI (Pest and Larastan), and the Composer `vcs` install the README will describe.
- **Prompt management on self-hosted.** It stays as it is today; the only open question is whether it works unchanged against v4.59.0. That surfaces in the export validation.

## Out of scope

- Model definitions sync command: self-hosted Langfuse ships the common model prices and missing ones get added by hand. Emitting usage keys that match those definitions is in scope, under the usage tickets.
- Scores and feedback (`create_score`): evaluation, not tracing.
- Multimodal and non-agent surfaces (embeddings, images, audio, transcription).
- The compliance decision on whether apps may send PHI to Langfuse: it isn't ours to make. The package only provides content capture and masking.
