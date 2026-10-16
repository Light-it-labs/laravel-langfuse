# Parity research: span attributes on the wire, resource/scope, export transport

Scope: what goes over the wire for each observation, and how it gets there. Python side is `langfuse-python` at tag **v5.0.2**. Server facts come from `langfuse/langfuse` **v4.59.0** (`packages/shared/src/server/otel/OtelIngestionProcessor.ts`, "OIP" below; `web/src/server/otel/processOtelIngestion.ts`; `packages/shared/src/server/ingestion/ingestionAttribution.ts`). Server facts only decide whether a wire difference changes what Langfuse stores. They never justify a difference on their own.

Accepted on purpose and not re-litigated here: OTLP/JSON instead of protobuf, scope `lightit.laravel-langfuse` instead of `langfuse-sdk`, per-key metadata read back un-flattened (known_differences.json), the sibling tie-break (E11), the export pause (E13), and the `APP_ENV` fallback for the environment (E9).

## 0. Method: what each side actually sends

Both SDKs ran the same scenario against an in-process HTTP sink on 127.0.0.1. No real service was contacted.

- **Python:** `uv run --with langfuse==5.0.2 --with opentelemetry-proto`, OTel SDK 1.45.1. The protobuf body was decoded with `ExportTraceServiceRequest` + `MessageToDict`.
- **Ours:** a Testbench app with `langfuse.host` pointed at the sink. The gzipped JSON body was decoded as sent.

The scenario covered:
- a root span with every metadata value type;
- a generation with model, parameters, usage, cost and completion start, failing with `level=ERROR`;
- `level=ERROR` with no message;
- an explicit `level=DEFAULT`;
- `{}` and `[]` I/O;
- string and list metadata;
- an event;
- an exception inside a context manager;
- an `@observe` that raises;
- `propagate_attributes`;
- `trace_context` with and without a parent;
- `set_trace_as_public`.

The excerpts below come from those captures.

## 1. Envelope: resource, scope, span fields

| Item | Python (captured) | Ours (captured) | Verdict / fix |
|---|---|---|---|
| Content type | `application/x-protobuf` | `application/json` | Accepted. |
| Resource attributes | `telemetry.sdk.language=python`, `telemetry.sdk.name=opentelemetry`, `telemetry.sdk.version=1.45.1`, `service.instance.id=<uuid4 per process>`, **`langfuse.environment=staging`**, **`langfuse.release=rel-1`**, `service.name=unknown_service:python` (`resource_manager.py:622-629`, plus OTel `Resource.create` defaults) | `service.name=<app.name>`, `telemetry.sdk.language=php`, `telemetry.sdk.name=laravel-langfuse`, `telemetry.sdk.version=<pkg version>` (`OtelTracePayload.php:32-39`) | **Gap.** E9 says environment and release are "stamped on every observation and on the resource". The resource half was never built. The server reads span attributes first and the resource second (OIP `extractEnvironment` 2514-2536, `release` 676-681), so stored values don't change today. Resource attributes do surface as `resourceAttributes.*` trace metadata, though. **Fix:** add `langfuse.environment` and `langfuse.release` (when non-null) to the resource in `OtelTracePayload::wrap`, taking them from the same resolution as `Tracer::environment()` and the release. The other telemetry.* keys are fine as they are. |
| Scope | `name=langfuse-sdk`, `version=5.0.2`, `attributes=[public_key=pk-…]` (`resource_manager.py:266-270`) | `name=lightit.laravel-langfuse`, `version=<pkg>`, no attributes | Scope name accepted. The `public_key` scope attribute only lands in `scope.attributes` metadata, so leave it out. |
| Span `kind` | `SPAN_KIND_INTERNAL` (1) on every span | omitted (0, UNSPECIFIED) | Cosmetic: the server never reads `kind`. Optional fix: emit `'kind' => 1` in `OtelSpan::toArray`. One line, and it makes the span valid OTel "internal". |
| Span `flags` | `256` (has-is-remote bit) | omitted | Ignore. |
| `status` | always present, `{}` when UNSET | omitted when UNSET | Equivalent. |
| Span events | `exception` event (type, message, full stacktrace, escaped) when an exception escapes `start_as_current_observation` | never | **Keep it this way.** OIP never reads exception events (only gen_ai events, 1567-1580, 2115+), and a stacktrace can carry PHI. |
| ids | 16/8 random bytes; base64 in protobuf JSON | lowercase hex (`OtelIds.php`) | Correct for OTLP/JSON. |
| Timestamps | `time_ns()` | `OtelTimestamp` decimal ns strings | Equivalent (E11 aside). |

## 2. Span attributes, key by key

Python's write path:
- At start, `LangfuseObservationWrapper.__init__` (`span.py:316-413`) writes `type`, then `environment`, then `release`, then the `create_*_attributes` output.
- `update()` (`span.py:815-918`) writes whatever is non-None. The latest value wins per key.
- `on_start` (`span_processor.py:229-266`) adds the propagated attributes and `is_app_root` **before** any of these.

Our path:
- `SpanEncoder::encode` (`SpanEncoder.php:25-86`) renders the final state once, at end.
- Null values are filtered out (`:82`).

A single render at end is fine, because Python's per-key last-write-wins ends in the same state. The exceptions are noted per row.

| Key | Python value / example | Ours / example | Verdict / fix |
|---|---|---|---|
| `langfuse.observation.type` | always; `"span"`, `"generation"`, `"event"`, … (`span.py:317-321`) | always (`SpanEncoder.php:31`) | Match. |
| `langfuse.environment` | on every span when the client environment (`LANGFUSE_TRACING_ENVIRONMENT`, no validation) or a propagated value is set. A propagated value wins (`span.py:328-339`). Absent otherwise; the server then uses `default`. | propagated, then configured, then `APP_ENV` if valid, lowercased (`SpanEncoder.php:39`, `Tracer.php:545-557`) | `APP_ENV` fallback accepted (E9). Python sends a configured env verbatim, even `Production`, while we lowercase and validate it. Keep ours. |
| `langfuse.release` | on every span: `release` arg, then `LANGFUSE_RELEASE`, then the **first set of** `RENDER_GIT_COMMIT, CI_COMMIT_SHA, CIRCLE_SHA1, SOURCE_VERSION, TRAVIS_COMMIT, GIT_COMMIT, GITHUB_SHA, BITBUCKET_COMMIT, BUILD_SOURCEVERSION, DRONE_COMMIT_SHA` (`client.py:333-337`, `_utils/environment.py:6-34`) | `LANGFUSE_RELEASE` only (`config/langfuse.php`, `Tracer.php:533-537`) | **Gap.** Fix: make the config default `env('LANGFUSE_RELEASE')`, then the same ten env vars in that order. |
| `langfuse.version` | the observation's `version`, else the propagated one. On the root the observation value wins, because the wrapper writes after `on_start`. | `$observation->version ?? $propagated->version` (`:38`) | Match. |
| `langfuse.observation.level` | written **only when passed**, including an explicit `"DEFAULT"` (captured: `default-level` has `level=DEFAULT`) | `Default` is never written (`:32-34`) | Cosmetic (the server defaults to DEFAULT). Optional fix: track "level was set" and emit it whenever it was set. |
| `langfuse.observation.status_message` | when passed | when set (`:35`) | Match. |
| OTel `status` | `set_status(ERROR, description=status_message of the same call)` whenever `level="ERROR"` is passed, at creation or update (`span.py:793-813`). The description is `None` when that call carried no message; captured `err-no-msg` → `status:{code:ERROR}`. It is never cleared by a later non-ERROR level. When an exception escapes `start_as_current_observation`, OTel sets `ERROR "RuntimeError: kaput"` and writes **no** level attribute. | `code=2` and the **final** status message iff the final level is ERROR (`:83-84`, `OtelSpan.php:51-56`) | Server-equivalent. The level attribute beats the status code, and the `status_message` attribute beats `status.message` (OIP 607-627). Edge: Python ERROR then WARNING keeps status ERROR, but the stored level is WARNING either way. No fix. |
| `langfuse.observation.input` / `.output` | `_serialize`: `str` as is, `None` omitted, anything else `json.dumps(obj, cls=EventSerializer)` with **default separators `", "`/`": "` and `ensure_ascii=True`** (`attributes.py:157-161`). Captured: `[{"role": "user", "content": "hi ✓"}]`, `42`, `true`, `{}` | `content()`: string as is, else `json_encode` with `UNESCAPED_SLASHES\|UNESCAPED_UNICODE\|PRESERVE_ZERO_FRACTION\|PARTIAL_OUTPUT_ON_ERROR` (`:92-106`). Captured: `[{"role":"user","content":"hi ✓"}]` | Bytes differ, but the server JSON-parses both to the same value. Keep the bytes. The **values** differ for NaN, big ints, dates, enums, exceptions and invalid UTF-8: see §3. |
| `langfuse.observation.metadata.<k>` | dict metadata: one attribute per top-level key. None skipped. Each value `json.dumps(v, cls=EventSerializer, separators=(",",":"), ensure_ascii=False)`; strings quoted (`attributes.py:164-213`) | per key, same flags as above (`:48-50`) | Byte-identical for plain scalars, lists and dicts (captured: `str`, `numstr`, `int`, `float` `1.0`, `float2` `0.1`, `bool`, `list`, `nested`, `unicode`). Diverges for special values (§3). |
| `langfuse.observation.metadata` (bare key) | **non-dict** metadata (a string, a list, a number) → one attribute holding the JSON value. Captured: `"\"a plain string metadata\""`, `"[1,2]"` (`attributes.py:195-200`) | Never written. A list array becomes `metadata.0`, `metadata.1`, …. A mask returning a non-array becomes `metadata.masked` (`Masker.php` `applyToMetadata`). | **Gap.** Fix: when the (masked) metadata is a non-empty list (`array_is_list`), or the mask returns a non-array, emit a single `langfuse.observation.metadata = json(value)` instead of per-key attributes. |
| `langfuse.observation.model.name` | generation-like only, when passed | generation-like only (`:58`) | Match. |
| `langfuse.observation.model.parameters` | `_serialize(dict)`, spaced separators: `{"temperature": 0.2, "max_tokens": 10, "stop": ["x"]}` | compact: `{"temperature":0.2,"max_tokens":10,"stop":["x"]}` | Server-equivalent. Special values per §3. |
| `langfuse.observation.usage_details` | `{"input": 10, "output": 5}` | `{"input":10,"output":5}` | Equivalent. |
| `langfuse.observation.cost_details` | `_serialize(dict)`: `{"input": 0.001, "output": 0.002}` (`attributes.py:144`) | **never sent.** `Observation` has no cost field and `update()` takes no cost parameter. | **Gap.** An explicit cost overrides server pricing (oracle I2), and there is no other way to record a cost for an unpriced model. Fix: add `array<string,float>\|null $costDetails` to `Observation::update` / `Langfuse::updateCurrentObservation` / `startObservation`, and encode it as `self::json(...)` under `langfuse.observation.cost_details` for generation-like types. Coordinate with the generation-content agent. |
| `langfuse.observation.completion_start_time` | `_serialize(datetime)` → JSON-quoted ISO: `"\"2024-01-02T03:04:05.123456Z\""`. The fraction is omitted when microseconds are 0. | `"\"2024-01-02T03:04:05.123456Z\""`, always 6 digits (`:67-69`, `OtelTimestamp.php:64-67`) | Equivalent (the server JSON-parses either form, OIP 3431-3448). |
| `langfuse.observation.prompt.name` / `.version` | string / **int** (`intValue`), only when the prompt is not a fallback (`attributes.py:137-142`) | string / int → `{"intValue":"3"}` (`OtelSpan.php:87`) | Match (the server accepts int64 as a decimal string, OIP 1634-1640). The fallback rule belongs to the prompt agent. |
| `user.id`, `session.id` | propagated string. Python only requires ≤200 chars (`propagation.py:633-662`). | propagated. **Also requires US-ASCII** (`PropagatedAttributes.php:147-154`) | **Wire gap** (cross-ref, observe/context agent): Python sends `josé`, we drop it with a warning. Python's ASCII constraint applies only to `as_baggage`. Fix: drop the ASCII check, or apply it only to whatever crosses a process boundary as a header. |
| `langfuse.trace.name` | propagated string | propagated (`:43`) | Match. |
| `langfuse.trace.tags` | propagated list → `arrayValue` of strings, merged and de-duplicated in order | `arrayValue` (`:44`, `OtelSpan.php:89-94`) | Match (captured identical). |
| `langfuse.trace.metadata.<k>` | propagated; values `_serialize_metadata_value`, ≤200 chars after encoding | per key, `self::json` (`:52-54`) | Match (captured identical). Special values per §3. |
| `langfuse.trace.public` | `boolValue true` from `set_trace_as_public()` (`span.py:429-452`) | `boolValue true` (`:45`) | Match. |
| `langfuse.internal.is_app_root` | `boolValue true` from `on_start` on every span that is expected to export, whose parent is not an expected-exported span of this processor, and that no same-trace baggage claim suppresses (`span_processor.py:319-345`). Captured on **every parentless root** (`root`, `decorated`, `decorated-ok`, `propagated-root`) **and on `trace_context` spans** (`remote-child`, `remote-no-parent`). Not on exported children. | never | Cosmetic for parentless roots: the server's root test is `!parentSpanId \|\| isAppRoot` (OIP 760), and the events table stores the flag. Fix (cheap and exact): emit `true` when `parentId === null`, and on spans placed with an explicit `traceId` (Python `trace_context`). **Not** on spans continuing a queued job's remote parent: that matches Python's baggage-claim suppression (oracle A5) and the A4 decision. |
| `langfuse.internal.as_root` | `boolValue true` on a span created with `trace_context={"trace_id": …}` (`client.py:692-695, 1284-1289, 1616-1619`). With no `parent_span_id`, Python also invents a **random phantom `parentSpanId`** (captured `remote-no-parent`). | never | **Gap** for the explicit API. `Langfuse::startObservation/observe(traceId:, parentObservationId:)` is our `trace_context`. Python makes that span the trace root (OIP 1042-1044: trace name, I/O and the rest come from it). Ours, with a parent id, is a plain child of an observation the server may never see. Fix: carry an `asRoot` flag on `Observation` when `placement()` used the explicit `traceId`, and emit `as_root=true` (plus `is_app_root=true`). Without a parent id ours is already a true root, so no phantom parent is needed. Keep `continueTrace()` (queued jobs) marker-free per A4. |
| `langfuse.experiment.*` | experiments only | none | Out of scope. |

## 3. Value serialization (Python `EventSerializer` vs our `json_encode`)

Python: `_utils/serializer.py:38-234`. Ours: `SpanEncoder::json` / `content` (`SpanEncoder.php:92-106`). Metadata values were captured side by side. Python I/O differs from the metadata column only in separators and ASCII escaping.

| Input value | Python (metadata value, captured) | Ours (captured) | Verdict |
|---|---|---|---|
| `"hello"`, `"00123"` | `"\"hello\""`, `"\"00123\""` | same | ✓ |
| `5`, `True`, `1.0`, `0.1` | `5`, `true`, `1.0`, `0.1` | same | ✓ |
| `None` value in metadata | key skipped | key skipped (`Observation.php:110`) | ✓ |
| list / nested dict | `[1,"a",null]`, `{"a":{"b":[1,2]},"c":"d"}` | same | ✓ |
| non-ASCII, `/` | `"héllo ✓ /slash"` raw | same | ✓ |
| `NaN` / `inf` | `"\"NaN\""` / `"\"Infinity\""` (`-Infinity`). In I/O: `"nan": "NaN"` | **`0` / `0`** (PARTIAL_OUTPUT replaces them silently) | **Corruption.** Port the rule. |
| int beyond ±(2⁵³−1) | `"\"1152921504606846976\""` (a string) | `1152921504606846976` (a bare number; JS loses precision above 2⁵³) | **Gap.** Port the rule. |
| aware datetime | `"\"2024-01-02T03:04:05.123456Z\""`, `Z` for UTC, offset otherwise (`+02:00`), fraction omitted when 0. Naive → local tz. `date` → `"2024-01-02"`. | Carbon → `"\"2024-01-02T03:04:05.123456Z\""` (UTC, always 6 digits). **Plain `DateTimeImmutable` → `{"date":"2024-01-02 03:04:05.123456","timezone_type":2,"timezone":"Z"}`** | **Gap** for non-Carbon `DateTimeInterface`. Port the rule (ISO 8601 keeping the offset, `Z` for UTC). |
| bytes | valid UTF-8 → decoded string. Invalid → `"\"<not serializable bytes>\""`. | PHP strings are bytes. Valid → string. Invalid UTF-8 inside JSON → **`null`**. Invalid UTF-8 as a **top-level string input/output, name or status message** → the **whole span is dropped** with "Dropped a Langfuse span that could not be encoded" (`OtlpBatches.php:40-46`, verified) | **Data loss, P1.** Python can never drop a span for this. Fix: in the value normaliser, replace an invalid-UTF-8 string with `<not serializable bytes>` (the Python rule for bytes). Scrub (`mb_scrub`) every bare string attribute (name, status message, model, user/session id, string I/O) in `SpanEncoder` so the outer `json_encode` cannot fail. |
| backed enum | `enum.Enum` → its `.value`: `"\"red\""` | `"\"red\""` | ✓ |
| pure (unit) enum | n/a | **`0`** (partial output) | Gap. Use `->name`, the closest analogue of Python's value. |
| exception | `"\"ValueError: boom\""` (`TypeName: str(e)`) | **`{}`** | Gap. Use `class_basename($e) . ': ' . $e->getMessage()`. |
| pydantic / dataclass / plain object | `model_dump()` / `asdict()` / `vars()` (includes `_private`) → `{"k":"v","n":1}` | `JsonSerializable` via `jsonSerialize()`, else public props → `{"k":"v","n":1}` | Accept the PHP rule. Public-only properties are the safer analogue. |
| set / tuple / UUID / Path | list / list / string / string | n/a (PHP has no such types; `Ramsey\Uuid` is `JsonSerializable` → string) | ✓ |
| empty dict `{}` | `"{}"` | PHP `[]` → `"[]"`. Only `stdClass` / `(object)[]` gives `"{}"` | PHP cannot tell them apart. Accept and document. |
| circular reference | the type name | recursion → `null` (partial) | Port: `"<ClassName>"`. |
| depth > 20 | `"<dict>"` / `"<list>"` placeholder | json depth 512, then the whole value becomes `'null'` | Port: cap at 20 with a `"<array>"` / `"<ClassName>"` placeholder. |
| unencodable (resource, closure) | `"<not serializable object of type: X>"` (quoted), never raises | resource → `null` (partial); closure → `{}`. Total failure → literal `'null'` (`:105`) | Port: `"<resource>"`, `"<Closure>"`. Final fallback `"\"<not serializable object of type: X>\""`. |

**Fix (one change, P1):** add a small `ValueSerializer` (an EventSerializer port) that walks a value before `json_encode`:
- floats NaN/±INF → `"NaN"`/`"Infinity"`/`"-Infinity"`;
- ints outside ±(2⁵³−1) → strings;
- `DateTimeInterface` → Python-style ISO;
- `BackedEnum` → value, `UnitEnum` → name;
- `Throwable` → `"Short: msg"`;
- invalid-UTF-8 strings → `<not serializable bytes>`;
- depth cap 20;
- recursion guard;
- resources and closures → placeholders.

Then use it in `SpanEncoder::json`, in `content()`'s non-string branch, for trace metadata, and in `PropagatedAttributes::metadata`'s length check. Keep the current flags, so the metadata bytes keep matching Python's compact form.

Also `Masker::apply` tests `json_encode($masked) === false` (`Masker.php`). A masked value containing NaN therefore fails that test and the **whole field is replaced by the fallback**. Python's mask path has no such check. Run that check through the same serializer, which never fails.

## 4. Attribute budget

Python:
- caps a span at OTel `max_span_attributes` (default **128**, `OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT`);
- never evicts existing keys;
- drops the **newest metadata keys** first;
- reserves slots for core keys not yet written (7 for span-like and event types, 14 for generation-like ones: `span.py:84-113`);
- logs one warning naming up to 5 dropped keys (`span.py:116-242`).

Ours has no cap. Any number of metadata keys is sent.

Verdict: low impact, since it only bites above ~110 metadata keys, but it is a real wire difference and Python decides. Fix (P3), in `SpanEncoder`:
- compute `free = 128 − (non-metadata attributes) − (reserved keys absent) − (trace-metadata keys, which Python writes first in on_start)`;
- keep the first `free` observation-metadata keys in insertion order;
- `Log::warning` once per span in Python's wording.

## 5. Transport

| Item | Python | Ours | Verdict / fix |
|---|---|---|---|
| Endpoint | `{base_url}/api/public/otel/v1/traces`, overridable by `LANGFUSE_OTEL_TRACES_EXPORT_PATH` (`span_processor.py:192-198`) | fixed (`ExportTracesRequest.php:45-48`) | P3: honour `LANGFUSE_OTEL_TRACES_EXPORT_PATH` (config agent's call). |
| Auth | `Authorization: Basic b64(pk:sk)` | same, via Saloon `BasicAuthenticator` (`LangfuseConnector.php:39-45`) | ✓ (captured identical) |
| Langfuse headers | `x-langfuse-sdk-name: python`, `x-langfuse-sdk-version: 5.0.2`, **`x-langfuse-public-key: pk-…`**, `x-langfuse-ingestion-version: 4`; `additional_headers` merged over them (`span_processor.py:176-190`) | `x-langfuse-ingestion-version: 4`, `x-langfuse-sdk-name: laravel-langfuse`, `x-langfuse-sdk-version: <pkg>` (`ExportTracesRequest.php:79-88`) | SDK name accepted. `x-langfuse-public-key` is unused by the v4.59.0 OTel route (`processOtelIngestion.ts`, `ingestionAttribution.ts` read only sdk-name and sdk-version), but adding it costs one line (P3). `additional_headers` belongs to the config agent. |
| Other headers | `User-Agent: OTel-OTLP-Exporter-Python/1.45.1`, `Accept: */*`, `Accept-Encoding: gzip, deflate` | `User-Agent: GuzzleHttp/8`, `Accept: application/json` | Ignore. |
| Compression | gzip by default. Precedence: arg, then `LANGFUSE_OTEL_COMPRESSION`, then `OTEL_EXPORTER_OTLP_TRACES_COMPRESSION`, then `OTEL_EXPORTER_OTLP_COMPRESSION`; `gzip`/`none`, case-insensitive; an invalid value falls through, with a warning only for the first two (`span_processor.py:75-125`) | always gzip (`ExportTracesRequest.php:83, 90-95`) | Default matches. P3: support the same `gzip`/`none` chain (needed behind proxies that mangle gzip). |
| Timeout | `timeout` (`LANGFUSE_TIMEOUT`, default 5 s) is the **total deadline per export**, retries included, and also the BatchSpanProcessor `export_timeout_millis` (`client.py:346`, `span_processor.py:200-227`) | 5 s request timeout, connect timeout `min(2, timeout)` (`ExportTracesRequest.php:62-70`), one attempt | Equivalent budget. The connect cap is E13's. |
| Retries | `_OTLPHTTPClient.export` (`opentelemetry/exporter/otlp/common/http.py`): up to 6 attempts inside the deadline on 429/502/503/504 and connection errors. Backoff `2^n × U(0.8,1.2)` s; `Retry-After` honoured; a connection error is retried once immediately. Other 4xx/5xx are not retried. | `$tries = 1` (`ExportTracesRequest.php:32`, overriding the connector's 3), then the E13 pause on 5xx/429/401/403/timeout/connection error | Known difference (E13). With a 5 s budget Python fits about two retries (1 s, 2 s). Optional P3: one retry on 429/502/503/504 or a connection error when the jittered backoff or `Retry-After` fits the remaining budget; pause only after that fails. |
| Batch size | `max_export_batch_size = flush_at` (`LANGFUSE_FLUSH_AT`, OTel default 512); `schedule_delay = flush_interval` (default 5 s); `max_queue_size` 2048, oldest dropped (`span_processor.py:220-227`) | `flush_at` 512, `flush_interval` 5 s, buffer 2048, drop oldest (`Tracer.php:403-420`) | ✓ (inline drain replaces the timer; E2). |
| Request cap | `LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES` (default 64 MiB, invalid → default plus warning), measured on uncompressed protobuf; an oversized **batch is dropped** (`span_processor.py:58-72`) | 64 MiB constant, measured on uncompressed JSON; batches are **split**, and only an oversized span is dropped (`OtlpBatches.php`) | Splitting is a deliberate improvement. P3: read `LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES` into the exporters' `$maxRequestBytes`, which no config currently sets. |
| Failure | logged, batch dropped, never raises | logged, dropped, never raises (`HttpExporter.php:52-76`) | ✓ |

## 6. Things Python sends that we never send

1. `langfuse.observation.cost_details`: **P1** (§2).
2. Bare `langfuse.observation.metadata` for non-dict metadata: P2 (§2).
3. `langfuse.internal.as_root` on explicitly placed spans: P2 (§2).
4. `langfuse.internal.is_app_root` on roots and explicitly placed spans: P2 (§2).
5. Resource `langfuse.environment` / `langfuse.release`: P2 (§1; E9 already promised it).
6. Release from CI env vars: P2 (§2).
7. `level: "DEFAULT"` when explicitly set: P3.
8. `kind: SPAN_KIND_INTERNAL`, `x-langfuse-public-key`, scope `public_key`, `service.instance.id`, `flags`: P3 or ignore (§1, §5).
9. Exception span events: **do not add** (the server ignores them, and they risk PHI).
10. Phantom random parent on `trace_context` without a parent id: **do not copy**. It's a Python artefact; `as_root` already makes the span the root.

## 7. Prioritized change list

**P1: data loss or silent corruption**
1. **Never drop a span for invalid UTF-8.** Run `mb_scrub` on every bare string attribute in `SpanEncoder` (name, status message, model, user/session/trace name, version, string I/O, prompt name, tags). Map invalid-UTF-8 strings inside JSON values to `<not serializable bytes>`. Test: a string input of `"\xe2\x9c"` still exports its span.
2. **Port EventSerializer** as a `ValueSerializer` used by `SpanEncoder::json` / `content` and `PropagatedAttributes::metadata`. It covers NaN/±Inf → strings, |int| > 2⁵³−1 → string, `DateTimeInterface` → Python ISO, `UnitEnum` → name, `Throwable` → `"Short: msg"`, depth 20, recursion, resource/closure placeholders, and the fallback `"<not serializable object of type: X>"`. Also make `Masker::apply`'s encodability check use it, so NaN no longer fully masks a field.
3. **Add `cost_details`** (API + `Observation` + `langfuse.observation.cost_details` for generation-like types).

**P2: wire parity with stored or visible effect**

4. **`as_root` + `is_app_root`** on spans placed by an explicit `traceId` (Python `trace_context`), and **`is_app_root`** on every parentless root, events included. None on `continueTrace` (queued-job) spans.
5. **Non-dict metadata** (a non-empty list, or a non-array mask result) → a single `langfuse.observation.metadata` attribute instead of `metadata.0…` / `metadata.masked`.
6. **Resource `langfuse.environment` / `langfuse.release`** in `OtelTracePayload::wrap`, as E9 states.
7. **Release fallback** to the ten CI env vars, in Python's order.
8. (Cross-ref, observe/context agent) Drop the US-ASCII requirement on `user.id` / `session.id`. Python accepts any string of ≤200 chars.

**P3: cosmetic or configurability**

9. Emit `langfuse.observation.level` whenever it was set explicitly, including `DEFAULT`.
10. Attribute budget of 128, with Python's reserved-slot rule and warning.
11. Compression chain (`LANGFUSE_OTEL_COMPRESSION` → `OTEL_EXPORTER_OTLP_TRACES_COMPRESSION` → `OTEL_EXPORTER_OTLP_COMPRESSION`, `gzip`/`none`), `LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES`, `LANGFUSE_OTEL_TRACES_EXPORT_PATH`.
12. `kind: 1` on spans and the `x-langfuse-public-key` header.
13. Optional: one retry within the timeout budget for 429/502/503/504 or a connection error (honouring `Retry-After`) before E13 pauses.

**No change (accepted):**
- I/O JSON spacing and ASCII escaping (the server parses them to the same value);
- OTel status description semantics (the server prefers the attributes);
- `completion_start_time` fraction digits;
- `[]` versus `{}` for empty PHP arrays;
- no exception events;
- no phantom parent;
- `service.name` = app name;
- telemetry.sdk.* values;
- protobuf versus JSON;
- scope name;
- environment lowercasing and the `APP_ENV` fallback (E9).

Changes 1–7 and 9–12 alter bytes pinned by `tests/Unit/OtelEncodingTest.php` and `tests/Feature/HttpExporterTest.php`. Update those tests in the same change.
