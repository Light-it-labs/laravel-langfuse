# Python SDK tests as the parity oracle

Type: research
Status: resolved
Blocked by:

## Question

Langfuse ships no SDK-agnostic conformance suite, but the Python SDK v5's own tests pin its behaviour precisely, and its CI runs them against a Langfuse started from Docker Compose with the same headless `LANGFUSE_INIT_*` bootstrap as `docker/langfuse`. What do those tests assert, and how do we turn them into a parity check for this package?

- From `langfuse/langfuse-python` `tests/unit` (`test_otel.py`, `test_observe.py`, `test_propagate_attributes.py`, `test_mask_otel_spans.py`, `test_span_processor.py`, `test_span_filter.py`, `test_parse_usage_model.py`, `test_metadata_attribute_limit.py`, `test_initialization.py` and any other tracing-related file): a checklist of the behaviours they pin, as exact span names, attribute keys and values, hierarchy and status per feature. Cite the file and test for each. Mark each one as applicable to `laravel/ai`, not applicable (and why), or open.
- From `tests/e2e` and `.github/workflows/ci.yml`: how they start Langfuse, how they read traces back (endpoints, retry and timeout), and which server flags they set.
- How a differential harness would work: run one synthetic scenario through the Python SDK and through this package against the local Langfuse 4.59.0 (the latest release), read both back from `/api/public/v2/observations`, and diff. What has to be normalised (ids, timestamps, SDK name and version), and which scenarios Python can express without `laravel/ai`.

Findings go in [research/python-parity-oracle.md](../research/python-parity-oracle.md). They feed the wrapper (07), masking (08), lifecycle (10), streaming (11) and fake (12) tickets, and the pilot acceptance plan.

## Answer

Full findings in [research/python-parity-oracle.md](../research/python-parity-oracle.md), read at langfuse-python v5.0.2 (`35f8e7e`) and the server at v4.59.0.

**Findings**
- **No SDK-agnostic suite exists.** The Python tests are still the oracle: `tests/unit` pins span attributes, and `tests/e2e` pins what reads back. The checklist maps each pinned behaviour to applies, N/A or open, with citations. It is the parity test list for the implementation.
- **Metadata encoding** was the one finding that changed a decision. The server only per-key decodes and deep-flattens metadata for `langfuse-sdk` scopes. Verified on the local 4.59.0, the outcome is recorded in [lifecycle](10-export-and-runtime-lifecycle.md) E9: observation metadata goes as one JSON blob (flattened like Python's), trace metadata goes per key JSON-encoded, and we never claim the `langfuse-sdk` scope. The oracle doc's claim that per-key JSON would show `"prod"` with its quotes didn't hold on 4.59.0, where it reads back decoded.
- **The tests confirm decisions already taken:**
  - **Wrapper (07):** the error path gives ERROR plus the message and rethrows, and success writes no level.
  - **Propagation:** merge and union, with validation at 200 characters after JSON encoding.
  - **Masking (08):** the mask sees only fields the caller set. On failure, input and output get the raw fallback string, and each metadata key gets it JSON-encoded.
  - **Export (10):** a 64 MiB request cap drops oversized batches without logging the payload, and a failed export never blocks later batches.
  - **Streaming (11):** output is the concatenated text. An abandoned stream ends exactly once, with no error from Python's side. Our safety net's WARNING is the deliberate divergence.
- **No Python test covers** deterministic sampling, `LANGFUSE_TRACING_ENABLED`, `release`, or `flush()` leaving unended spans unsent. Our own tests own those.
- **4.59.0 is no longer the newest release.** 4.60–4.62 shipped on 15–16 Oct. The pilot stays pinned to 4.59.0 because production runs it. The contract stays "self-hosted v4.x".
- **Python CI's events-table flags are no-ops** on 4.59.0, so `docker/langfuse/compose.yml` needs no change.

**Harness, for the spec**
- A Pest e2e suite (`tests/E2e`, opt-in via `LANGFUSE_E2E=1`) runs against `docker/langfuse`. It polls `/api/public/v2/observations` (60 s timeout, 0.5 s interval), as Python does.
- A differential script runs the same manual scenarios through a pinned `langfuse==5.0.2` and through the package, then diffs the read-back after normalising ids, timestamps, `scope.*`, `resourceAttributes.*`, `attributes` and SDK identity. Costs are compared with a tolerance.
- On 4.59.0, `/api/public/v2/observations` returns strings containing a backslash unescaped, which is invalid JSON, so the harness parses leniently. It also needs `fields=...,time` to read `completionStartTime`. Both were found while verifying the Phase 1 core.
- Scenarios that need `laravel/ai` (auto-tracing) can't be expressed in Python. They're checked against the [trace shape](06-trace-shape-in-langfuse.md) instead.
