# Research: Python SDK tests as the parity oracle

Answers [issues/14-python-parity-test-oracle.md](../issues/14-python-parity-test-oracle.md).

## Sources

- **Python SDK tests:** `langfuse/langfuse-python` default branch at commit **`35f8e7ee0c9c450cecf059563edbab14656a9fd1`** (= tag `v5.0.2`, released 2026-10-16). [Python SDK tracing surface](python-sdk-tracing-surface.md) read `v5.0.1`. The only v5.0.2 change that touches tracing is a perf fix to the attribute-limit check, plus e2e tests that now expect flattened metadata keys (PR #2001).
- **Citations** use `file::test_name`, with paths relative to `tests/` in that repo, for example `unit/test_otel.py::test_span_hierarchy`.
- **Server-side facts** come from `langfuse/langfuse` at tag **`v4.59.0`**: `packages/shared/src/server/otel/OtelIngestionProcessor.ts` (`OIP.ts` below), `packages/shared/src/server/ingestion/ingestionAttribution.ts`, `web/src/server/otel/processOtelIngestion.ts`, the env schemas (`packages/shared/src/env.ts`, `worker/src/env.ts`, `web/src/env.mjs`) and `docker-compose.yml`. Also server PR **#18436** (merged 2026-10-08, an ancestor of v4.59.0).
- The current package was read at `src/Otel/OtelTracePayload.php` and `src/Requests/ExportTracesRequest.php`.

## Findings that change our plans

1. **The server treats metadata differently for real Langfuse SDKs.** Since PR #18436 (in v4.59.0), ingestion JSON-decodes each `langfuse.{observation,trace}.metadata.<key>` value and deep-flattens it, but only when all of these hold:
   - the scope name starts with `langfuse-sdk`;
   - the scope version's major is ≥5 for Python or ≥6 for JS;
   - the language, taken from the `x-langfuse-sdk-name` header or else `telemetry.sdk.language`, is Python or JS.

   Sources: `OIP.ts` `shouldDecodeMetadataValues` and `ingestionAttribution.ts:28-32`. Our scope is `lightit.laravel-langfuse`, so the gate never opens for us. Two consequences:
   - If we copied Python's per-key JSON encoding, the UI would show `"prod"` with its quotes.
   - Python v5 reads nested metadata back as dotted keys (`context.nested`; e2e tests changed in PR #2001). Ours would read back as one key holding a JSON string.

   Non-`langfuse-sdk` scopes also get every leftover span attribute copied into `metadata.attributes` (`OIP.ts:465`, `:1142`).

   A metadata blob (a single `langfuse.observation.metadata` attribute holding a JSON object) is parsed and flattened for any scope (`OIP.ts` `extractMetadata`). That is a candidate route to the same read-back shape without claiming to be the Python SDK. It still has to be verified on 4.59.0.

   This contradicts checklist row 20 of the tracing-surface research ("Match v5 encoding"). **Decide the scope and metadata encoding before tickets 07, 08 and 12 are written.**
2. **4.59.0 is no longer the latest release.** v4.60.0 (2026-10-15), v4.61.0 and v4.62.0 (2026-10-16) exist. Python CI does not pin a server version at all: each run downloads `docker-compose.yml` from langfuse `HEAD`.
3. **Three of the server flags Python CI sets do nothing.** `LANGFUSE_ENABLE_EVENTS_TABLE_V2_APIS`, `LANGFUSE_ENABLE_EVENTS_TABLE_OBSERVATIONS` and `LANGFUSE_EXPERIMENT_INSERT_INTO_EVENTS_TABLE` are absent from the v4.59.0 env schemas, and GitHub code search finds them nowhere in the server repo. v4.59.0 already defaults to `LANGFUSE_MIGRATION_V4_WRITE_MODE=events_only`.
4. **Several behaviours have no test at all.** These are:
   - the parsing of `LANGFUSE_TRACING_ENABLED`;
   - the no-op with a warning when keys are missing;
   - `release`;
   - validation of the client-default environment;
   - deterministic trace-id sampling. Only `sample_rate=0` is tested, and `e2e/test_core_sdk.py::test_create_trace_sampling_zero` is skipped as flaky;
   - that `flush()` leaves unended spans unsent. `unit/test_otel.py::test_shutdown_and_flush` is skipped.

   For these, the source code reading in the tracing-surface research is the only reference.
5. **Python does not normalise usage keys.** The OpenAI drop-in sends raw `prompt_tokens`/`completion_tokens`/`total_tokens` (`unit/test_openai.py::test_chat_completion_exports_generation_span`). The LangChain parser invents its own keys, such as `input_cached_tokens` and `cache_creation_input_tokens` (`unit/test_parse_usage_model.py`). The server maps the OpenAI keys only when all three are present. With `prompt_tokens` and `completion_tokens` alone it keeps them as sent and adds `total` (`e2e/test_core_sdk.py::test_end_generation_with_openai_token_format` versus `::test_that_generation_like_properties_are_actually_created`). The parity target for usage is therefore Langfuse's priced keys, as ticket 09 decides, not what Python happens to emit.
6. **Strings are encoded differently by field.** String input and output are sent raw. Strings in metadata, and in the metadata mask fallback, are JSON-quoted.

## Parity checklist

Verdicts: **Applies** (to the laravel/ai package), **N/A** (with the reason), **Open** (a decision is pending). All attribute keys are the strings from `LangfuseOtelSpanAttributes` (`langfuse/_client/attributes.py:28-71`).

### A. Trace and observation creation, nesting, ids

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| A1 | With no active span, `start_observation` starts a new trace. `langfuse.observation.type` defaults to `"span"`. The span id has 16 hex characters and the trace id 32. | `unit/test_otel.py::test_basic_span_creation`, `::test_trace_id_generation` | Applies |
| A2 | Children and grandchildren share the trace id, and `parentSpanId` is the direct parent's span id. | `unit/test_otel.py::test_span_hierarchy`, `::test_complex_scenario`, `::test_multiple_generations_in_trace` | Applies (agent → generation/tool, sub-agent under its tool) |
| A3 | The first exported span whose parent is not exported gets `langfuse.internal.is_app_root=true`. Exported children don't. A standalone root generation carries it. | `unit/test_app_root_detection.py::test_exported_parent_suppresses_exported_child_app_root`, `::test_filtered_parent_marks_exported_children_as_app_roots`; `unit/test_metadata_attribute_limit.py::test_later_updates_do_not_evict_attributes_after_metadata_cap` | Open. The v2 API's `isRootObservation` is true for "observations without a physical parent and observations marked as app roots" (`raw_client.py` docstring), and trace creation keys on `!parentObservationId || as_root` (`OIP.ts:1042-1044`). Our parentless roots therefore don't need the flag; emitting it would be cosmetic parity. |
| A4 | `trace_context={"trace_id"[, "parent_span_id"]}` uses that trace id and sets `langfuse.internal.as_root=true`. The server then creates the trace from that span (`OIP.ts:1043`). | `unit/test_otel.py::test_custom_trace_id`, `::test_custom_parent_span_id`; `e2e/test_core_sdk.py::test_create_trace_with_id_and_generation` | Open for queued agents (05): a job span that joins the dispatching trace must not become a second root, so it should **not** copy `as_root`. |
| A5 | A remote-parented span is an app root unless baggage `langfuse_trace_id` equals its own trace id. | `unit/test_app_root_detection.py::test_same_trace_baggage_claim_suppresses_local_app_root`, `::test_different_trace_baggage_claim_does_not_suppress_local_app_root` | N/A (no OTel baggage in PHP). It does confirm that a joined job must carry no root marker. |
| A6 | `update(name=…)` and `update_current_span(name=…)` rename the observation. | `unit/test_otel.py::test_span_name_update`, `::test_update_current_span_name`, `::test_update_current_generation_name` | Applies (wrapper update) |
| A7 | `create_trace_id(seed)` is `sha256(seed)[:16].hex()` and the seeded observation id is `sha256(seed)[:8].hex()`. Unseeded ids come from the OTel random generator. | `unit/test_otel.py::test_trace_id_with_seed`, `::test_observation_id_with_seed`, `::test_id_generation_consistency` | Applies (helper; also useful to the harness) |
| A8 | 100 concurrent traces each read back with the correct name and metadata. | `e2e/test_core_sdk.py::test_concurrency`; `unit/test_otel.py::test_async_span_operations`, `::test_context_propagation_async` | Applies (Octane isolation, 10) |

### B. Observation types

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| B1 | `langfuse.observation.type` is lowercase `span`, `generation`, `agent`, `tool`, `chain`, `retriever`, `evaluator`, `embedding`, `guardrail` or `event`. The v2 API returns it uppercase (`SPAN`, `AGENT`, …). | `unit/test_otel.py::test_start_as_current_observation_types`, `::test_start_observation`; `e2e/test_core_sdk.py::test_start_as_current_observation_types` | Applies. Auto-tracing uses agent, generation and tool; the wrapper exposes the rest. |
| B2 | Generation-like types (`generation`, `embedding`) persist model, model parameters, usage, cost and `completion_start_time`. | `e2e/test_core_sdk.py::test_that_generation_like_properties_are_actually_created` | Applies |
| B3 | `event` is ended at creation. `update()` on it is a no-op that logs "Attempted to update LangfuseEvent observation…". | `unit/test_otel.py::test_langfuse_event_update_immutability`, `::test_start_observation` | Open (only if the wrapper exposes events) |

### C. Input, output, metadata

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| C1 | Dict and list I/O are JSON-encoded. **Strings are sent raw**, for example `"the input"` or `"2"`. On read, the v2 API returns I/O as a raw string, and the Python helpers parse it only when it starts with `{` or `[`. | `unit/test_otel.py::test_span_attributes`; `unit/test_metadata_attribute_limit.py::test_metadata_over_limit_at_start_keeps_core_attributes`; `unit/test_openai.py::test_streaming_chat_completion_exports_ttft`; `support/utils.py::_parse_json_string` | Applies |
| C2 | Each top-level metadata key becomes `langfuse.observation.metadata.<key>`, a compact JSON value with **strings quoted**: `"hello"`→`'"hello"'`, `"123"`→`'"123"'`, `5`→`'5'`, `True`→`'true'`, nested→`'{"a":{"b":[1,2]},"c":"d"}'`, NaN→`'"NaN"'`, ints beyond 2⁵³→a quoted string, datetime→`'"2024-01-02T03:04:05Z"'`. Non-ASCII stays raw, matching JS `JSON.stringify`. | `unit/test_otel.py::test_metadata_values_are_json_encoded`, `::test_metadata_json_matches_js_json_stringify`, `::test_string_fast_path_matches_event_serializer_and_js`, `::test_big_int_metadata_value_survives_otlp_encoding` | **Open.** The server decodes these only for `langfuse-sdk` scopes (finding 1). Our options: raw strings (today's behaviour), a JSON blob, or claiming the SDK scope. |
| C3 | Non-dict metadata goes on the bare key `langfuse.observation.metadata`, JSON-encoded. | `unit/test_otel.py::test_non_dict_metadata_is_json_encoded` | Open (same as C2) |
| C4 | `None` metadata values are skipped (logged at debug), so an update never erases an earlier value. Updates merge per key. | `unit/test_otel.py::test_none_metadata_value_keeps_earlier_value_on_update`, `::test_none_metadata_value_is_debug_logged`, `::test_span_attributes` | Applies |
| C5 | On read, an observation's `metadata` is its own metadata merged with the propagated trace metadata, plus server keys `scope.*` and `resourceAttributes.*`, plus `attributes` for non-SDK scopes. Trace metadata is the root's. | `e2e/test_decorators.py::test_merge_metadata_and_tags`; `support/utils.py::user_metadata`; `OIP.ts:465` | Applies (harness normalisation) |
| C6 | Trace input and output are the root observation's input and output. | `e2e/test_core_sdk.py::test_create_update_current_trace` (`root.input == "test_input"`); `support/utils.py::TraceSnapshot.input` | Applies (decided in 06) |
| C7 | `@observe` input is `{"args": [...], "kwargs": {...}}` and its output is the return value. `capture_input`/`capture_output=False` stops automatic capture, but a manual `update_current_span(input/output)` still lands, and the type is kept. | `e2e/test_decorators.py::test_nested_observations`, `::test_disabled_io_capture`; `unit/test_observe.py::test_capture_output_false_preserves_type_when_current_span_is_updated` | Applies to 07. Open: the input shape for a PHP closure. |

### D. Trace-level attributes and `propagate_attributes`

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| D1 | Key mapping (`propagate_attributes` argument → attribute):<br>• `trace_name` → `langfuse.trace.name`<br>• `user_id` → `user.id`<br>• `session_id` → `session.id`<br>• `tags` → `langfuse.trace.tags` (a string array)<br>• `metadata` → `langfuse.trace.metadata.<k>` (JSON-encoded like C2)<br>• `version` → `langfuse.version`<br>• `environment` → `langfuse.environment` (never stored as metadata)<br>• `prompt` → `langfuse.observation.prompt.name` plus `langfuse.observation.prompt.version` (an **int**) | `unit/test_otel.py::test_trace_update`; `unit/test_propagate_attributes.py::test_user_id_uses_correct_attribute_name`, `::test_session_id_uses_correct_attribute_name`, `::test_version_attribute_key_format`, `::test_tags_attribute_key_format`, `::test_environment_propagates_to_child_spans`, `::test_prompt_client_propagates_to_child_spans` | Applies. Metadata encoding is Open per C2. |
| D2 | On entry the attributes are written to the current span and to every span started inside the block. Spans started before or after the block don't get them. | `unit/test_propagate_attributes.py::test_current_span_gets_attributes`, `::test_early_propagation_all_spans_covered`, `::test_late_propagation_only_future_spans_covered`, `::test_spans_outside_context_unaffected` | Applies |
| D3 | It works with no active span. | `::test_propagate_with_no_active_span` | Applies |
| D4 | Nesting:<br>• Scalars: the inner value wins and the outer one is restored on exit.<br>• Metadata merges per key, with the inner value winning; an empty inner dict keeps the outer metadata.<br>• Tags are the outer tags followed by the inner ones.<br>• Nesting never clears `user_id` or `session_id`. | `::test_nested_contexts_inner_overwrites`, `::test_after_inner_context_outer_restored`, `::test_nested_metadata_merges_additively`, `::test_nested_metadata_inner_overwrites_conflicting_keys`, `::test_triple_nested_metadata_accumulates`, `::test_metadata_merge_with_empty_inner`, `::test_metadata_merge_preserves_user_session`, `::test_tags_nested_contexts_inner_appends`, `::test_trace_name_nested_contexts_inner_overwrites` | Applies |
| D5 | Validation drops values with a warning and never raises:<br>• Values must be strings of ≤200 characters (200 passes, 201 is dropped); a non-string `user_id`, `trace_name` or `version` is dropped.<br>• Metadata values are JSON-encoded **first**, then checked against the 200 limit (`"a"*198` passes, `"b"*199` is dropped).<br>• A `None` metadata value is dropped with a warning ("Propagated attribute 'metadata.<k>' is None. Dropping value.").<br>• Invalid metadata entries are dropped one at a time.<br>• An invalid tag is dropped and the others are kept; an empty tag list writes no attribute. | `::test_user_id_over_200_chars_dropped`, `::test_exactly_200_chars_accepted`, `::test_201_chars_rejected`, `::test_non_string_user_id_dropped`, `::test_metadata_length_limit_applies_after_json_encoding`, `::test_none_metadata_value_is_dropped_with_warning`, `::test_mixed_valid_invalid_metadata`, `::test_tags_validation_with_invalid_tag`, `::test_empty_tags_list`, `::test_none_values_ignored` | Applies. How the length is measured depends on C2. |
| D6 | Environment:<br>• Accepted: lowercase `[a-z0-9_-]`, not starting with `langfuse`, at most 40 characters.<br>• Dropped: `Production`, `langfuse-prod`, `prod.us`, `""`, 41 characters, values with newlines, `123`.<br>• A propagated environment beats the client default, but only inside the block. | `::test_environment_exactly_40_chars_is_accepted`, `::test_invalid_environment_is_dropped`, `::test_environment_overrides_client_default_inside_context` | Applies. Today we send `app.env` without validating it. |
| D7 | Prompt linking:<br>• Accepted forms: a PromptClient, a dict `{name, version}` or a duck-typed object; a digit-string version is converted to an int.<br>• A fallback prompt is never linked, and a missing name or non-integer version drops the link.<br>• An explicit prompt on the observation wins, and the inner prompt wins when nested. | `unit/test_propagate_attributes.py::test_prompt_dict_propagates_to_child_spans`, `::test_prompt_version_digit_string_coerced_to_int`, `::test_fallback_prompt_not_linked`, `::test_prompt_without_valid_version_dropped`, `::test_explicit_prompt_takes_precedence_over_propagated`, `::test_nested_prompt_inner_overwrites`, `::test_prompt_composes_with_outer_propagated_attributes` | Applies (`LangfusePrompts` link) |
| D8 | `as_baggage=True` writes W3C baggage `langfuse_<key>`. It is off by default. | `unit/test_propagate_attributes.py` class `TestPropagateAttributesBaggage` | N/A (no OTel propagation in PHP; cross-process goes through Laravel `Context`, ticket 05) |
| D9 | `set_trace_as_public()` sets `langfuse.trace.public=true`, which reads back as `public: true`. | `e2e/test_core_sdk.py::test_create_trace` | Open (optional) |
| D10 | Read-back aggregation, which the Python tests treat as how the platform works:<br>• The trace name is the latest explicit `trace_name`; without one, it falls back to the root's name (`trace_name == "query-generation"`).<br>• user, session, version, release and environment take the latest non-empty value.<br>• Tags are the union; `public` is true if any observation is public. | `support/utils.py::TraceSnapshot`; `unit/test_e2e_support.py::test_trace_snapshot_aggregates_trace_attributes_like_the_platform`, `::test_trace_snapshot_name_falls_back_to_root_trace_name`; `e2e/test_core_sdk.py::test_create_generation` | Applies (harness) |
| D11 | A v2 `userId` filter returns only the observations that carry `user.id`. | `e2e/test_core_sdk.py::test_get_generations_by_user` | Applies: propagate to every observation, not only the root |

### E. Masking

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| E1 | `mask` applies to the input, output and metadata of every SDK observation, both at creation and on update. | `e2e/test_core_sdk.py::test_mask_function` | Applies (08) |
| E2 | The mask only sees fields the caller set: never `None`, and never a field that was not provided. No phantom attributes appear. | `unit/test_otel.py::test_unset_attributes_are_never_passed_to_the_mask`, `::test_unset_attributes_stay_unset_when_created_with_metadata_only` | Applies |
| E3 | The mask is called once per field. Metadata arrives as the whole dict, and keys the mask adds become attributes. | same tests (`seen == [{"k": 1}]`, `email` added) | Applies |
| E4 | When the mask fails:<br>• Input and output become the **raw** string `<fully masked due to failed mask function>`.<br>• Dict metadata has **each** key set to the JSON-encoded fallback.<br>• Empty or non-dict metadata gets the bare key with the encoded fallback.<br>• Keys masked successfully in earlier writes stay.<br>• The call never fails. | `unit/test_otel.py::test_failed_mask_on_update_masks_each_metadata_key`, `::test_failed_mask_on_start_masks_each_metadata_key`, `::test_failed_mask_keeps_string_fallback_for_empty_dict_metadata`, `::test_failed_mask_keeps_string_fallback_for_non_dict_values`; `e2e/test_core_sdk.py::test_mask_function` | Applies. The encoding of the metadata fallback is Open per C2. |
| E5 | Whether propagated attributes are masked is not tested. In the source they are not. | none | Open (08) |
| E6 | `mask_otel_spans` export hook:<br>• It gets a read-only snapshot of the batch: ids, parent, name, scope name and version, attributes and resource attributes. It can return sparse `set`/`delete` patches.<br>• Set beats delete, and an invalid set value deletes the attribute.<br>• An invalid patch drops only that span. An exception, an invalid result or an unknown id drops **the whole batch**.<br>• It runs after `should_export_span` and covers `langfuse-sdk` spans too. | `unit/test_mask_otel_spans.py::test_mask_otel_spans_receives_whole_span_snapshot`, `::test_mask_otel_spans_exception_drops_batch`, `::test_mask_otel_spans_invalid_result_drops_batch`, `::test_mask_otel_spans_unknown_identifier_drops_batch`, `::test_mask_otel_spans_invalid_patch_drops_only_that_span`, `::test_mask_otel_spans_invalid_set_value_deletes_attribute`, `::test_mask_otel_spans_set_wins_when_key_is_deleted_and_set`, `::test_mask_otel_spans_runs_after_should_export_span_filter`, `::test_mask_otel_spans_runs_for_langfuse_sdk_spans` | Open (an optional fail-closed layer for PHI, 08) |
| E7 | Media (data URIs) is extracted before masking. | `unit/test_mask_otel_spans.py::test_export_stage_media_*`, `unit/test_otel.py::test_media_with_masking` | N/A (multimodal is out of scope) |

### F–H. Sampling, `tracing_enabled`, span filtering

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| F1 | With a `TraceIdRatioBased(0)` provider and `sample_rate=0`, nothing is exported. | `unit/test_otel.py::test_sampling` | Applies |
| F2 | An explicit `sample_rate=0.0` beats `LANGFUSE_SAMPLE_RATE=1.0`. | `unit/test_initialization.py::test_zero_sample_rate_parameter_is_preserved` | Applies (config precedence) |
| F3 | Deterministic sampling by trace id is **not tested**. The e2e test for rate 0 is skipped. | `e2e/test_core_sdk.py::test_create_trace_sampling_zero` (skipped) | Open (the harness can check it, see below) |
| G1 | With `tracing_enabled=False`, `start_observation`, `update`, `start_as_current_observation` and `propagate_attributes` export nothing. | `unit/test_otel.py::test_disabled_tracing` | Applies |
| G2 | With tracing disabled, `get_trace_url()` returns `None`. | `e2e/test_core_sdk.py::test_generate_trace_url_client_disabled` | Open (only if we add a trace-URL helper) |
| H1 | Default export filter: scope `langfuse-sdk`, or any attribute with the exact `gen_ai.` prefix, or a known LLM scope. Everything else is dropped. A `should_export_span` that raises drops the span and logs "should_export_span callback raised an error". | `unit/test_span_filter.py` (all); `unit/test_otel.py::test_default_filter_*`, `::test_should_export_span_exception_drops_span_and_logs_error` | N/A (we emit only our own spans). The server uses the same `langfuse-sdk` prefix check (finding 1). |
| H2 | Multi-project routing and dropping spans from other projects. | `unit/test_otel.py` class `TestMultiProjectSetup` | N/A (one project per app) |

### I–J. Usage, cost, model

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| I1 | `langfuse.observation.usage_details` and `langfuse.observation.cost_details` are JSON object strings, for example `{"input":10,"output":5,"total":15}`. | `unit/test_otel.py::test_generation_span`, `::test_multiple_generations_in_trace` | Applies (pinned in `OtelEncodingTest`) |
| I2 | The server stores the keys as sent and does not recompute a given `total` (`input 100 + output 200, total 500` stays 500). An explicit `cost_details` makes `total_cost` equal to the cost's `total`. | `e2e/test_core_sdk.py::test_create_generation_complex`, `::test_end_generation_with_data` | Applies |
| I3 | Server mapping of OpenAI keys: the triplet `prompt/completion/total_tokens` becomes `input/output/total`. The pair without `total_tokens` stays unmapped, with `total` added. | `e2e/test_core_sdk.py::test_end_generation_with_openai_token_format`, `::test_that_generation_like_properties_are_actually_created` | Applies: emit canonical keys (09) and never rely on server mapping |
| I4 | With usage and a known model, the server prices the observation (`total_cost > 0` for `gpt-3.5-turbo`). | `e2e/test_decorators.py::test_nested_observations` | Applies |
| I5 | The OpenAI drop-in sends raw OpenAI usage keys. On error, the source also sends `cost_details` zeros (`openai.py:1328-1333`); no test asserts this. | `unit/test_openai.py::test_chat_completion_exports_generation_span` | N/A as a format; it shows Python does not normalise |
| I6 | LangChain usage parsing subtracts cache reads and audio from `input`, emits `input_cached_tokens`, `cache_creation_input_tokens`, `input_modality_*` and `cache_creation_ephemeral_*`, and never subtracts `priority*` keys. | `unit/test_parse_usage_model.py` (all) | N/A (LangChain only; its keys differ from Langfuse's priced `input_cache_read`) |
| J1 | `langfuse.observation.model.name` is a string. `langfuse.observation.model.parameters` is a JSON object, nested values included. | `unit/test_otel.py::test_generation_span`, `::test_complex_model_parameters` | Applies |
| J2 | On read, non-string parameter values come back as JSON strings (`"stop": '["user-1","user-2"]'`). | `e2e/test_core_sdk.py::test_create_generation` | Applies (harness compares what is read back) |
| J3 | The OpenAI drop-in fills defaults (`max_tokens: "Infinity"`, `top_p: 1`, `frequency_penalty: 0`, `presence_penalty: 0`) and adds `service_tier`, `reasoning_effort` and `verbosity` when they are set. | `unit/test_openai.py::test_chat_completion_exports_generation_span`, `::test_chat_completion_captures_reasoning_parameters`, `::test_chat_completion_captures_request_service_tier`; `e2e/test_decorators.py::test_async_nested_openai_chat_stream` | Open (laravel/ai `StartingStep->options` names; don't invent defaults) |
| J4 | `langfuse.observation.completion_start_time` is a JSON-encoded ISO string and reads back exactly. | `e2e/test_core_sdk.py::test_end_generation_with_data` | Applies (11) |

### K–L. Status, level, errors, streaming

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| K1 | `level="ERROR"`, at creation or on update and for every type, sets the OTel status to ERROR with description = `status_message` (`None` when no message is given). The last update wins. Non-ERROR levels leave the status UNSET. | `unit/test_otel.py::test_error_level_in_span_creation`, `::test_error_level_in_span_update`, `::test_generation_error_level_in_creation`, `::test_multiple_error_updates`, `::test_error_without_status_message`, `::test_non_error_levels_dont_set_otel_status`, `::test_different_observation_types_error_handling` | Applies |
| K2 | A successful call writes **no** `langfuse.observation.level`. | `unit/test_openai.py::test_chat_completion_with_none_choices_does_not_crash` | Applies (don't emit DEFAULT) |
| K3 | When the wrapped function raises, its observation gets `level=ERROR` and `status_message=str(exception)`, and the exception is re-raised. The rest of the tree still exports. | `e2e/test_decorators.py::test_exception_in_wrapped_function` | Applies (07) |
| K4 | A provider error gives the generation `ERROR` with a status message containing the error, and no output attribute. The exception propagates. | `unit/test_openai.py::test_chat_completion_error_marks_generation_error` | Applies |
| K5 | SDK-internal errors are logged at ERROR and never raised. | `unit/test_error_logging.py::test_catch_and_log_errors_logs_error_silently`; `unit/test_resource_manager.py::test_create_score_logs_error_instead_of_raising`; `unit/test_metadata_attribute_limit.py::test_hard_guard_never_raises` | Applies |
| L1 | Streaming:<br>• `completion_start_time` is taken from the first chunk.<br>• Output is the concatenated text (`"2"`).<br>• `langfuse.observation.metadata.finish_reason='"stop"'`.<br>• Usage comes from the final chunk.<br>• Tool calls that follow content are preserved. | `unit/test_openai.py::test_streaming_chat_completion_exports_ttft`, `::test_openai_stream_handles_trailing_azure_content_filter_chunk`, `::test_streaming_chat_completion_preserves_tool_calls_after_content` | Applies (11) |
| L2 | `break` out of a stream still finalises the generation with the partial output and `completion_start_time`. It is finalised exactly once across close, exit and aclose. | `unit/test_openai.py::test_openai_stream_break_still_finalizes_generation`, `::test_fallback_sync_stream_finalizes_once`, `::test_fallback_async_stream_close_and_exit_finalize_once` | Applies (11, abandoned stream) |
| L3 | An `@observe` generator ends its span when exhausted. `close()` or garbage collection of an abandoned generator ends it **once, with no update** (no output, no error). Children keep the generator's context. | `unit/test_observe.py::test_sync_generator_wrapper_close_ends_span_without_exhaustion`, `::test_sync_generator_wrapper_del_ends_span_when_abandoned`, `::test_async_generator_wrapper_aclose_ends_span_without_exhaustion`; `e2e/test_decorators.py::test_generator_as_return_value` | Applies (11, 07) |

### M–O. Export lifecycle, limits, identity

| # | Asserted behaviour | Citation | Verdict |
|---|---|---|---|
| M1 | `flush()` exports every ended span, and read-back succeeds after it. | `e2e/test_core_sdk.py::test_flush` | Applies (10) |
| M2 | `flush_at`/`flush_interval` come from the constructor, else from `LANGFUSE_FLUSH_AT`/`LANGFUSE_FLUSH_INTERVAL`. They set the batch size and the schedule delay in ms. | `unit/test_span_processor.py::test_span_processor_uses_constructor_flush_settings_without_env`, `::test_span_processor_uses_env_flush_settings_when_constructor_omits_them` | Applies loosely (10) |
| M3 | The request cap is `LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES`, default 64 MiB; an invalid value falls back to the default with a warning. An oversized batch is dropped with a "Dropping span batch" warning that never logs the payload, and later batches still go out. | `unit/test_span_processor.py::test_default_exporter_enforces_max_batch_size_bytes_at_boundary`, `::test_oversized_batch_is_dropped_on_flush_without_blocking_later_batches`, `::test_default_exporter_uses_64_mib_limit_when_env_unset`, `::test_invalid_max_batch_size_bytes_falls_back_to_default_limit` | Applies (10). The server warns when a body exceeds 16 MB (`processOtelIngestion.ts`). |
| M4 | Compression is gzip by default. Precedence: argument > `LANGFUSE_OTEL_COMPRESSION` > `OTEL_EXPORTER_OTLP_TRACES_COMPRESSION` > `OTEL_EXPORTER_OTLP_COMPRESSION`. Matching is case-insensitive, and an invalid value falls through. | `unit/test_span_processor.py::test_default_exporter_compression_precedence`, `::test_client_otel_compression_sends_gzip_request` | Open (optional; the server route accepts `content-encoding: gzip`) |
| M5 | An exporter exception doesn't kill later exports. | `unit/test_mask_otel_spans.py::test_exporter_exception_does_not_stop_background_export_thread` | Applies (isolate export failures) |
| N1 | The OTel attribute-count cap (default 128) drops the newest metadata keys and never core attributes. Slots are reserved for later input/output/model/usage writes, and one warning names the observation and the dropped keys. | `unit/test_metadata_attribute_limit.py` (all) | N/A as a mechanism (no OTel SDK limit in PHP). Open: any server-side caps (`OtelIngestionProcessor.metadataDropped.test.ts` exists). |
| N2 | Ints beyond 2⁵³ and NaN/±Infinity become JSON strings, nested values included. | `unit/test_propagate_attributes.py::test_large_integer_metadata_becomes_json_string`, `::test_nested_large_integer_metadata_becomes_json_string`, `::test_non_finite_number_metadata_becomes_json_string` | Applies. PHP `json_encode` fails on NaN/INF, so guard for it. |
| N3 | The serializer never raises or hangs on circular, very deep or non-serializable values. | `unit/test_serializer.py::test_circular_reference`, `::test_deeply_nested_object_does_not_hang`, `::test_not_serializable`, `::test_max_depth_returns_type_name` | Applies |
| N4 | The v2 API truncates metadata values over 200 characters unless `expandMetadata=<keys>` is passed. | `langfuse/api/observations/raw_client.py` docstring | Applies (harness) |
| O1 | Export headers: `Authorization: Basic`, `x-langfuse-sdk-name: python`, `x-langfuse-sdk-version`, `x-langfuse-public-key` and `x-langfuse-ingestion-version: 4`. `additional_headers` merge case-insensitively and may override the ingestion version. | `unit/test_additional_headers_simple.py::test_span_processor_none_additional_headers_works`, `::test_span_processor_has_additional_headers_in_otel_exporter`, `::test_span_processor_mixed_case_override_replaces_ingestion_version` | Applies, apart from the SDK-name value. That value is Open: the server only recognises `python` and `javascript` (`ingestionAttribution.ts:92-123`). |
| O2 | Scope `langfuse-sdk`, version = SDK version, scope attribute `public_key` (`resource_manager.py:266-270`). Resource attributes: `langfuse.environment` and `langfuse.release`. Not tested beyond the filter tests. | `unit/test_span_filter.py::test_is_langfuse_span_true` | **Open, and the key decision** (finding 1) |
| O3 | Base URL precedence: `base_url` > `LANGFUSE_BASE_URL` > `host` > `LANGFUSE_HOST` > `https://cloud.langfuse.com`. Trailing slashes and paths are kept as given. | `unit/test_initialization.py` (all) | Applies loosely (config) |

## How Python's e2e suite runs Langfuse and reads traces back

**Startup** (`.github/workflows/ci.yml`, job `e2e-tests`):
1. Download `docker-compose.yml` from langfuse `HEAD` (unpinned).
2. Run `docker compose up -d` with these settings:
   - `TELEMETRY_ENABLED=false`
   - `NEXT_PUBLIC_LANGFUSE_RUN_NEXT_INIT=true`
   - `LANGFUSE_S3_MEDIA_UPLOAD_ENDPOINT=http://localhost:9090`
   - `LANGFUSE_INGESTION_QUEUE_DELAY_MS=10`
   - `LANGFUSE_INGESTION_CLICKHOUSE_WRITE_INTERVAL_MS=10`
   - `QUEUE_CONSUMER_EVENT_PROPAGATION_QUEUE_IS_ENABLED=true`
   - the three no-op `EVENTS_TABLE` flags from finding 3
3. Provision headlessly with `LANGFUSE_INIT_ORG_ID`, `LANGFUSE_INIT_PROJECT_ID=7a88fb47-…`, `LANGFUSE_INIT_PROJECT_PUBLIC_KEY`/`SECRET_KEY` and the `USER_*` variables, the same mechanism as our `docker/langfuse/compose.yml`.
4. Health check: up to 20 attempts, 5 s apart, of `HEAD /api/public/health` plus an SDK call that asserts the project id.
5. Run tests in two shards with `-n 4` workers. Tests that touch shared state run serially (`conftest.py::SERIAL_E2E_NODEIDS`). The pytest timeout is 180 s.

**Read-back** (`support/utils.py`, `support/retry.py`):
- Request: `GET /api/public/v2/observations` with Basic auth (public/secret key) and these parameters:
  - `traceId`, or the filters `name`, `userId`, `type`, `sessionId`;
  - `fields=core,basic,time,io,metadata,model,usage,prompt,metrics,trace_context`;
  - `limit=1000`, following `cursor` until it is empty.
- The parameter `parseIoAsJson=true` is deprecated and returns a 400.
- Polling: `retry_until_ready`, by default 12 s timeout and 0.25 s interval; CI raises these to 60 s and 0.5 s with `LANGFUSE_E2E_READ_TIMEOUT_SECONDS`/`_INTERVAL_SECONDS`. It retries on `NotFoundError`/`LangfuseNotFoundError` and until `min_count` observations are present and a predicate holds, for example "exactly one `isRootObservation`".
- Cleanup of the response:
  - Several rows per span can appear until ClickHouse merges them; keep the row with the latest `updatedAt` for each id.
  - Sort by `startTime`.
  - Map `""` to `null` for the string fields the v2 API blanks (`name`, `statusMessage`, `version`, `userId`, `sessionId`, `model`, `promptName`, `traceName`, `release`, …).
  - Parse I/O only when it starts with `{` or `[`.
  - Strip the `scope.*` and `resourceAttributes.*` metadata keys.
- There is no trace endpoint: trace-level values are derived client-side by `TraceSnapshot` (D10).

**What this means for `docker/langfuse/compose.yml`:**
- Keep it pinned to 4.59.0 to match production. Add an optional second tag (for example the latest 4.6x) only if the harness wants to catch upstream drift the way Python CI does.
- Pass `LANGFUSE_INGESTION_QUEUE_DELAY_MS` and `LANGFUSE_INGESTION_CLICKHOUSE_WRITE_INTERVAL_MS` through to the worker, as upstream v4.59.0 does (`docker-compose.yml:71-72`). Today they fall back to 15000 ms and 1000 ms (`env.ts`, `worker/src/env.ts`). The queue delay is read in `processEventBatch.ts`; whether it also slows the OTel path is not verified, but the ClickHouse write interval affects every write.
- Don't copy the three `EVENTS_TABLE` flags.
- `QUEUE_CONSUMER_EVENT_PROPAGATION_QUEUE_IS_ENABLED` and `LANGFUSE_MIGRATION_V4_ALLOW_PREVIEW_OPT_IN` already default to `true`.

## Differential harness design

**Goal.** One synthetic scenario runs through the Python SDK v5.0.2 and through this package against the same local Langfuse. Each run reads its trace back from `/api/public/v2/observations`, and the two read-backs are diffed after normalisation. The harness compares what the **server stores**, so encoding differences only show up where they change the stored result, which is exactly the parity that matters.

**Shape**
1. **Scenario file** (JSON, synthetic data only) with three parts:
   - client config: environment, release, sample rate, tracing on/off, and a named mask fixture such as `redact-key` or `always-throw`;
   - `propagate` blocks;
   - an observation tree. Each node has `type`, `name`, `input`, `output`, `metadata`, `model`, `model_parameters`, `usage_details`, `cost_details`, `level`, `status_message`, `completion_start_offset_ms`, `children` and `error`.
2. **Python runner:** a small script using `uv run --with langfuse==5.0.2`. It replays the tree with `start_as_current_observation(as_type=…)`, `propagate_attributes` and `update`, then calls `flush()` and prints `{scenario, trace_ids}`. Pass no `trace_context`: it would add `as_root` and a phantom parent (A4).
3. **PHP runner:** an Artisan command or Pest group in the pilot. It replays the same tree through the package's public wrapper (07), or for laravel/ai scenarios through a faked provider, then flushes and prints its trace ids.
4. **Fetcher:** reproduce `support/utils.py` (pagination, dedupe by `updatedAt`, retry until the expected count and exactly one root, `expandMetadata` for long keys).
5. **Normaliser:**
   - Ids: replace `id`, `parentObservationId` and `traceId` with tree paths (`root/agent:Support/generation:Support#0`), using sibling order by `startTime`.
   - Timestamps: drop `startTime`, `endTime`, `createdAt`, `updatedAt`, `latency` and `timeToFirstToken`. Keep the booleans "endTime set" and "completionStartTime set" and the ordering of siblings.
   - Drop `projectId`.
   - Metadata: drop the keys `scope.*`, `resourceAttributes.*` and `attributes`.
   - Configurable: either ignore `environment` and `release` or require them equal.
   - Apply the empty-string-to-null and I/O-parsing rules above.
   - Compare costs with a tolerance.
6. **Differ:** compare field by field per path. An allowlist of intended deviations (for example content capture off by default, and metadata decoding until finding 1 is settled) turns known gaps into warnings. Anything else fails.
7. **Placement:** outside the default Pest run, for example `tests/Parity` with its own `composer parity` script that requires the compose stack to be up.

**Scenarios Python can express without laravel/ai**

| Scenario | What it pins |
|---|---|
| Root generation with model, parameters, usage, cost and I/O | B2, I1–I4, J1–J2, J4 |
| `agent → generation → tool → generation` (tool loop) | A2, B1, trace shape from 06 |
| Sub-agent: `agent → tool → agent → generation` | A2 nesting under the tool |
| Failover: two generations under one agent, the first `ERROR` with `failed_over` metadata | K1, K4 |
| Tool error and agent error | K1, K3 |
| `propagate_attributes`: full set, nested, and invalid values (201 characters, `Production`, `None`) | D1–D7, D11 |
| Mask success, mask that throws, metadata mask that throws | E1–E4 |
| `tracing_enabled=false`, which must yield zero observations | G1 |
| Sampling: N seeded trace ids at rate 0.5; check that each runner kept exactly the ids `trace_id & (2⁶⁴−1) < rate·2⁶⁴` predicts | F1, F3 |
| Streaming-shaped generation (string output, `completion_start_time`, `finish_reason`) | L1, J4 |
| Metadata value matrix (string, numeric string, bool, nested, list, big int, NaN, non-ASCII) | C2–C5, N2. This is where finding 1 shows up. |
| Prompt link through `prompt={"name","version"}` after creating the prompt by API | D7 |

**Scenarios Python cannot express without laravel/ai.** For these, Python can only replay the shape we expect, which checks encoding, not behaviour:
- content taken from laravel/ai events (step messages, tool arguments and results);
- usage normalisation from real provider responses (09);
- failover triggered by a provider exception;
- stream chunk timing and abandoned HTTP streams (11);
- queued agents joining the dispatching trace through `Context`. The Python equivalent, `trace_context`, behaves differently (A4).
- approval resumptions starting a new trace;
- isolation of concurrent Octane coroutines;
- `conversationId` as the session;
- content capture off by default. Python's integrations have no switch for it; `capture_input=False` is the closest.

These stay in the pilot acceptance plan, checked against the 06 shape.
