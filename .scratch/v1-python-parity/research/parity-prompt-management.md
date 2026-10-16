# Parity: prompt management

Python reference: `langfuse/langfuse-python` at tag `v5.0.2` (commit `35f8e7e`). Paths below are relative to that repo.
Our side: `lightit/laravel-langfuse` at `de80d47` (main).

Verdicts:

- **same**: behaves as Python.
- **differs-justified**: PHP or Laravel makes the Python behaviour impossible or meaningless. The reason is given.
- **differs-should-fix**: we have the feature, but it behaves differently, and nothing in PHP forces the difference.
- **missing**: we have nothing for it.

## What we have today

`LangfusePrompts::resolve(string $name, string $fallback): string` (`src/LangfusePrompts.php:43`) is the only entry point. It:

- fetches `GET /api/public/v2/prompts/{rawurlencode(name)}?label=<config label>` (`src/Requests/GetPromptRequest.php:30-41`);
- accepts text prompts only, and only when the text is non-blank and `version` is an int (`src/LangfusePrompts.php:113-118`);
- caches `{text, version}` with `Cache::flexible` for `[fresh_seconds, stale_seconds]` = `[60, 86400]` (`src/LangfusePrompts.php:87-100`, `config/langfuse.php:37-42`);
- returns the raw template text with no `{{var}}` compilation;
- returns the `$fallback` string on any failure, when `prompts.enabled` is off, or when the payload is unusable;
- publishes `langfuse.prompt_name` and `langfuse.prompt_version` to `Context` on success and forgets them on fallback (`src/LangfusePrompts.php:76-82, 123-129`). The agent listener reads them right after calling `$agent->instructions()` and stamps them on every generation of the run (`src/Listeners/TraceAgentInvocations.php:431-447, 138-139`).

The manual tracing API takes the scalars `promptName` and `promptVersion` (`src/Langfuse.php:108-109, 181-182`) and emits them only on generation-like observations (`src/Tracing/SpanEncoder.php:70-71`).

## Python surface in one example

```python
prompt = langfuse.get_prompt("support/system", label="staging", cache_ttl_seconds=300,
                             fallback="You are {{tone}}.", max_retries=1, fetch_timeout_seconds=3)
prompt.is_fallback        # False when served by Langfuse
prompt.version, prompt.labels, prompt.tags, prompt.config, prompt.commit_message
text = prompt.compile(tone="terse")                       # {{var}} substitution
chat = langfuse.get_prompt("support/chat", type="chat")
messages = chat.compile(tone="terse", history=[{"role": "user", "content": "hi"}])  # placeholders
with langfuse.start_as_current_observation(name="llm", as_type="generation", prompt=prompt): ...
with propagate_attributes(prompt=prompt): ...              # links auto-instrumented generations
langfuse.create_prompt(name=..., prompt=..., labels=["production"], type="text", config={...})
langfuse.update_prompt(name=..., version=3, new_labels=["production"])
langfuse.clear_prompt_cache()
```

## Capability table

### Fetching: `get_prompt` parameters

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| F1 | Entry point returns a prompt object | `get_prompt(...) -> TextPromptClient \| ChatPromptClient`, `_client/client.py:3694-3705` | `resolve()` returns a `string`, `src/LangfusePrompts.php:43` | differs-should-fix | Add `Langfuse::getPrompt(...)`, also on the facade, returning `TextPrompt\|ChatPrompt` value objects. Keep `resolve()` as a thin wrapper, `getPrompt($name, fallback: $fallback)->prompt`, so existing Agents keep working. |
| F2 | `name` required, non-empty | Empty name raises `ValueError("Prompt name cannot be empty.")`, `client.py:3742-3743`; test `test_throw_if_name_unspecified` | No check. An empty name requests `/api/public/v2/prompts/`, gets no usable payload, and falls back. | differs-should-fix | Throw `InvalidArgumentException` on an empty name before fetching. |
| F3 | `version` selection | `version: Optional[int]` sent as a query param, `client.py:3698, 3858-3861`; cache key `name-version:N`, `_utils/prompt_cache.py:226-227`; test `test_get_valid_cached_chat_prompt_by_version` | missing. Only a label, from config. | missing | Add `?int $version` to `getPrompt` and `GetPromptRequest`. Send `version` only when set. |
| F4 | `label` selection per call | `label: Optional[str]`, `client.py:3699`; cache key `name-label:L`, `prompt_cache.py:229-230` | One global `langfuse.prompts.label` (default `production`), `config/langfuse.php:39`, `src/LangfusePrompts.php:89` | differs-should-fix | Add `?string $label` per call. Python has no global label, so the config key either goes or becomes the default used when the caller passes neither version nor label. Python parity says it goes; keeping it as an app-wide default is a Laravel convenience that does not change Python behaviour when unset. |
| F5 | `version` and `label` together | `ValueError("Cannot specify both version and label at the same time.")`, `client.py:3739-3740` | n/a | missing | Throw `InvalidArgumentException` when both are given. |
| F6 | Neither version nor label | Sends neither param, so the server serves `production`. Cache key `name-label:production`, `prompt_cache.py:232-234`. Test `test_get_fresh_prompt` asserts `version=None, label=None`. | Always sends `label=<config>` | differs-should-fix (minor) | Omit both query params when neither is set. The cache key still treats this as `label:production`. |
| F7 | `type` (`"text"` default, `"chat"`) | Overloads `client.py:3666-3692`. `type` only shapes the fallback. The fetched object follows the server's `type` (`client.py:3872-3875`). | Text only. A chat prompt has an array `prompt`, fails `is_string`, logs a warning and **always falls back** (`src/LangfusePrompts.php:116`). | missing | Add `string $type = 'text'` (or a `PromptType` enum). Build `ChatPrompt` whenever the response has `type: chat`, whatever `$type` says. |
| F8 | `cache_ttl_seconds` per call | `Optional[int]`, default `LANGFUSE_PROMPT_CACHE_DEFAULT_TTL_SECONDS` or 60, `prompt_cache.py:16-18, 172-177` | Global `fresh_seconds` (env `LANGFUSE_PROMPTS_FRESH_SECONDS`, 60) | differs-should-fix | Add `?int $cacheTtlSeconds` per call, defaulting to config. Have config read `LANGFUSE_PROMPT_CACHE_DEFAULT_TTL_SECONDS` first, then the current env name. |
| F9 | `cache_ttl_seconds=0` disables caching | Skips the cache read and fetches every call, `client.py:3753`. On failure it uses the fallback or raises; **no stale value** is served. Test `test_disable_caching_when_ttl_zero`. | Not expressible per call. `fresh_seconds=0` in config would still serve stale values and defer the refresh. | missing | When the TTL is `0`, bypass `Cache::flexible`: fetch synchronously, and on failure return the fallback or throw. |
| F10 | `cache_ttl_seconds` keyword-only | `TypeError` on positional use, test `test_throw_if_cache_ttl_seconds_positional_argument` | n/a | differs-justified | PHP has no keyword-only parameters. Put `name` first, document named arguments, and keep the parameter order Python's. |
| F11 | `fallback` (string or chat messages) | `Union[str, List[ChatMessageDict]]`, `client.py:3702` | `string $fallback`, required | differs-should-fix | Make it `string\|array\|null $fallback = null`, an array for chat. |
| F12 | No fallback means throw | With no fallback and no cache, the fetch error propagates, `client.py:3796`; test `test_throw_when_failing_fetch_and_no_cache` | Never throws, because a fallback is mandatory | differs-should-fix | Rethrow the fetch exception when `$fallback` is null or empty. Python checks `if fallback:`, so `''` and `[]` count as "no fallback" too. |
| F13 | `max_retries` | Default 2, clamped to `[0, 4]`, `client.py:3746-3748, 3896-3911`. Outer `backoff.constant` (1 s) on **any** exception, so 404 and 401 are retried too, `client.py:3854-3856`. | Connector-wide `tries = 3` (2 retries), `src/LangfuseConnector.php:22` | differs-should-fix | Add `?int $maxRetries` per call, clamped to `[0, 4]` with default 2. Set the request's `$tries = $maxRetries + 1`. |
| F14 | Retry policy | Outer: constant 1 s, any exception. Inner (Fern `http_client.py:123-125, 332-348`): up to 2 more tries per attempt on 408/409/429/5xx, exponential 1 s, 2 s with jitter, honouring `Retry-After` and `X-RateLimit-Reset` up to 60 s (`http_client.py:21-22, 99-120`). | Exponential 1 s, 2 s, retrying only connection errors and 429/502/503/504 (`src/LangfuseConnector.php:24-26, 51-58`). A 500, 408 or 409 is never retried, and `Retry-After` is ignored. | differs-should-fix | Give `GetPromptRequest` its own policy: constant 1000 ms with no exponential backoff, retrying every failure (`handleRetry` returns true), to mirror the outer layer. Reproducing the inner Fern layer exactly (nested retries, Retry-After) is listed as nice-to-have. It is reproducible, just low value. |
| F15 | `fetch_timeout_seconds` | Per call, sent as `request_options.timeout_in_seconds`, `client.py:3862-3866`. Default is the SDK `timeout` (`LANGFUSE_TIMEOUT`, 5 s), `client.py:346`. Test `test_using_custom_prompt_timeouts`. | Fixed `connectTimeout = 5`, `requestTimeout = 20` (`src/LangfuseConnector.php:30-32`). `langfuse.timeout` is ignored for prompts; only `ExportTracesRequest` reads it (`src/Requests/ExportTracesRequest.php:69`). | differs-should-fix | Default the request timeout of `GetPromptRequest` to `langfuse.timeout` (5 s), overridable with `?int $fetchTimeoutSeconds`. Today the cold-cache worst case is about 3 × 20 s + 3 s. |
| F16 | Name URL encoding | `urllib.parse.quote(name, safe="")`, so folder `/` becomes `%2F`, `client.py:4045-4056` | `rawurlencode($name)`, `src/Requests/GetPromptRequest.php:30-33` | same | none |
| F17 | Global on/off gate | None. `get_prompt` works even with `tracing_enabled=False`; the prompt cache is built regardless, `_client/resource_manager.py:274-275`. | `langfuse.prompts.enabled` (default `false`) short-circuits to the fallback, `src/LangfusePrompts.php:45-47` | differs-justified | Prompt management puts Langfuse in the request path, and the map makes it opt-in. Keep it, but in the Python shape: when disabled, act like a failed fetch. Return the `isFallback` prompt when a fallback was given, otherwise throw a clear "prompt management disabled" exception. |
| F18 | Logging | Fallback served: `warning`. Fetch error: `error`, `client.py:3768-3772, 3891-3893`. | One `warning` with the reason, `src/LangfusePrompts.php:58-61` | differs-should-fix (minor) | Log `error` on the fetch failure and `warning` when the fallback is served, as Python does. |

### Prompt objects (`langfuse/model.py`)

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| O1 | Metadata fields | `name, version, config, labels, tags, commit_message, is_fallback`, `model.py:114-129`. The API also returns `resolutionGraph`. | Only `text` and `version` are kept (`src/LangfusePrompts.php:120`) | missing | `final readonly class TextPrompt` / `ChatPrompt` with `public string $name, int $version, array $config, array $labels, array $tags, ?string $commitMessage, bool $isFallback`. Cache the raw response array rather than the object, so it survives deploys. |
| O2 | `is_fallback` flag | `True` only on the fallback client built at `client.py:3774-3794` | Implicit. Fallback means a bare string plus forgotten Context. | missing | `bool $isFallback` on both classes. |
| O3 | Fallback object shape | `name=name, version=version or 0, config={}, labels=[label] if label else [], tags=[], type=type`, `client.py:3774-3782` | n/a | missing | Build the fallback exactly so: version `$version ?? 0`, labels `[$label]` when given, config `[]`. |
| O4 | `TextPromptClient.prompt` (raw template) | `model.py:235` | Returned by `resolve()` | same in substance | `TextPrompt::$prompt`. |
| O5 | `compile(**vars)` on text | `TemplateParser.compile_template`, `model.py:84-111, 237-238`. Behaviour: `{{ name }}` with whitespace stripped; a missing variable leaves `{{name}}` in place; `None` becomes `""`; other values go through `str(value)`; an unmatched `{{` or a stray `}}` is left as-is; single braces and JSON are untouched; case-sensitive; one pass, so values are never re-parsed. Tests: `tests/unit/test_prompt_compilation.py:13-190`. | missing. The raw text is sent with `{{var}}` unrendered. | missing | Port `TemplateParser` literally, with `strpos` scanning and no regex, and port the compilation test table one-for-one. `compile(mixed ...$variables)` lets PHP call it Python-style (`$p->compile(topic: 'x')` or `$p->compile(...$array)`). |
| O6 | Stringifying non-string values | `str(value)`: `True` gives `True`, a dict gives its Python repr | n/a | differs-justified | PHP cannot produce Python reprs. Use `null` → `''`, scalar → `(string)`, bool → `'true'`/`'false'` (or Python's `'True'`/`'False'`, to be decided), array or object → `json_encode`. Document the difference. |
| O7 | `variables` | Names in template order, duplicates kept; chat counts message contents only, not placeholders, `model.py:240-243, 387-397` | missing | missing | `variables(): list<string>`. |
| O8 | `ChatPromptClient` parsing | Normalizes to `{type: message, role, content}` and `{type: placeholder, name}`, `model.py:278-299` | missing (chat prompts fall back, see F7) | missing | `ChatPrompt::$prompt` as a list of those two shapes. |
| O9 | Chat `compile(**kwargs)` | Messages: compile `content`. A placeholder in kwargs as a list expands each message, keeping extra fields such as `tool_calls`; `role` defaults to `NOT_GIVEN` and content is compiled. A non-list value or a non-dict item becomes `{role: NOT_GIVEN, content: str(v)}` with a warning. Unresolved placeholders stay as `{type: placeholder, name}` with one warning. `model.py:301-385`; tests `test_prompt.py:97-145`, `test_prompt_compilation.py:855` (tool calls kept). | missing | missing | Port as written, logging through `Log::warning`. |
| O10 | Equality | `__eq__` compares name, version, prompt and config, `model.py:245-254, 399-425` | n/a | differs-justified | PHP has no `==` overloading. Add `equals(self $other): bool` only if tests need it; value objects with `==` on public props come close. |
| O11 | `get_langchain_prompt` | `model.py:256-275, 427-471` | n/a | differs-justified | No LangChain in PHP. A `laravel/ai` adapter is nice-to-have (see N4). |

### Cache (`langfuse/_utils/prompt_cache.py` vs `Cache::flexible`)

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| C1 | Storage scope | In-process dict per client, `prompt_cache.py:153-166`, rebuilt after fork | Laravel cache store, shared by every worker or process that uses it | differs-justified | PHP-FPM has no long-lived process, so an in-memory cache would refetch on every request. The shared store is the closest equivalent. Octane could use an in-process cache but needs none. |
| C2 | Key | `{name}-version:{v}`, `{name}-label:{l}`, or `{name}-label:production`, `prompt_cache.py:220-236` | `langfuse.prompt.{label}.{name}` | differs-should-fix | `langfuse.prompt.{name}.version:{v}` or `.label:{l}`, defaulting to `label:production`. Because the store is shared, prefix it with a short hash of `host` + `public_key`, so two projects on one Redis cannot read each other's prompts. Python never has that problem, since its cache is per-client. |
| C3 | Fresh TTL | Expired when `now > put + ttl` (whole seconds), default 60, `prompt_cache.py:24-34` | `fresh_seconds` 60 via `Cache::flexible` | same | none |
| C4 | Stale lifetime | Never evicted on time. A stale entry is served forever (for the life of the process) until a refresh replaces it or a 404 evicts it, `client.py:3798-3837`. | Hard-expires at `stale_seconds` (86400) after the last successful put. The next call then blocks on a synchronous fetch, and falls back if Langfuse is down. | differs-justified (keep, document) | A shared persistent store has no process lifetime, so some ceiling is needed. Raise the default to something large, such as 7 days, or document it as the Laravel stand-in for "process lifetime". |
| C5 | Stale-while-revalidate | Returns the stale value and queues a refresh on a daemon thread, `client.py:3806-3825` | `Cache::flexible` returns the stale value and `defer()`s the refresh until after the response, job or command (`vendor/.../Cache/Repository.php` `flexible`) | differs-justified | PHP has no background threads. `defer()` is the idiomatic equivalent: same visible behaviour, refreshed after the unit of work. |
| C6 | Refresh deduplication | One in-flight task per key (`_processing_keys`, `prompt_cache.py:98-108`). A refresh is skipped when another caller has already replaced the entry, `prompt_cache.py:194-213`; test `test_skip_redundant_refresh_when_cache_already_updated`. | `defer` dedupes by key within one process. A cache lock plus the `created` timestamp check skips a refresh another process already did. | same in effect | none |
| C7 | Refresh failure | The task logs a `warning`, the stale value stays, and the next call queues another refresh, `prompt_cache.py:59-68` | `rescue()` in `DeferredCallbackCollection::invokeWhen` **reports** the exception through the app's exception handler, so it reaches error trackers such as Sentry. The stale value stays. | differs-should-fix | Catch inside the refresh closure and log a `warning`, as Python does, instead of letting a Langfuse outage page the app's error tracker after every response. |
| C8 | 404 on refresh evicts | `NotFoundError` deletes the entry, so the next call fetches again and then uses the fallback or throws, `client.py:3882-3888`; test `test_evict_prompt_cache_entry_when_refresh_returns_not_found` | The stale entry is served until `stale_seconds` runs out | differs-should-fix | On a 404 (after retries), `Cache::forget` the key and its `illuminate:cache:flexible:created:` companion. |
| C9 | Fallbacks not cached | The fallback is never written to the cache, so the next call fetches again | Same in the cache. But `$this->resolved[$name] = null` (`src/LangfusePrompts.php:63`) memoizes the failure for the instance. | differs-justified (with fix) | The memo exists because the tracer and laravel/ai both call `instructions()` in one invocation, which is PHP-specific double work. It is **ineffective today**: `LangfusePrompts` is not bound in the container (`src/LangfuseServiceProvider.php` has no binding), so each `app(LangfusePrompts::class)` call in `instructions()` (`tests/Support/Agents/ManagedAgent.php:17`, pilot `PilotAgent.php:23`) builds a new instance. Bind it `scoped`, or drop the memo and its docblock claim. Python has no negative cache, so a scoped binding is the most it should do. |
| C10 | `clear_prompt_cache()` | Clears everything, `client.py:4058-4066` | missing | missing | `Langfuse::clearPromptCache()`. The store cannot be enumerated, so keep a cache-held generation counter (`langfuse.prompt.generation`) in every key and bump it. |
| C11 | Invalidate on create/update | `invalidate(name)` removes every key that **starts with** `name`, a prefix quirk that also hits `name2`, `prompt_cache.py:183-188` | n/a | missing | Use a per-name generation counter (`langfuse.prompt.gen.{name}`) in the key, bumped by `createPrompt` and `updatePrompt`. Do not reproduce the prefix quirk; it is a Python bug, not behaviour anyone relies on. |
| C12 | Default TTL env var | `LANGFUSE_PROMPT_CACHE_DEFAULT_TTL_SECONDS`, `_client/environment_variables.py:174` | `LANGFUSE_PROMPTS_FRESH_SECONDS` | differs-should-fix (minor) | Read the Python name first (see F8). |
| C13 | Background refresh shutdown at exit | atexit joins the refresh threads, `prompt_cache.py:129-150`, `tests/unit/test_prompt_atexit.py` | n/a | differs-justified | No threads, so nothing to join. `defer` runs before the process ends. |

### Payload validation

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| V1 | Empty or blank text prompt | Accepted. Pydantic only requires a `str`. | Rejected, so it falls back (`trim($text) === ''`, `src/LangfusePrompts.php:116`) | differs-should-fix | Accept any string. Reject only a structurally invalid payload: missing `name` or `version`, or the wrong type for `prompt`. Treat that like a fetch error. |

### Authoring

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| A1 | `create_prompt` text/chat | Keyword arguments `name, prompt, labels=[], tags, type, config, commit_message`, `client.py:3939-4014`. Validates that a chat prompt is a list and a text prompt is a string. `POST /api/public/v2/prompts`. Invalidates the cache and returns a prompt client. | missing | missing | `Langfuse::createPrompt(...)` plus `CreatePromptRequest`. Same validation, cache invalidation (C11) and return type. |
| A2 | `update_prompt` labels | `update_prompt(name, version, new_labels=[])`, `PATCH /api/public/v2/prompts/{name}/versions/{version}`, url-encoded name, invalidates the cache, `client.py:4016-4043` | missing | missing | `Langfuse::updatePrompt(...)` plus `UpdatePromptVersionRequest`. |
| A3 | `api.prompts.list` / `delete` | Raw API only, `api/prompts/client.py:91, 246`. Not wrapped in the client. | missing | differs-justified | Python does not wrap them either. Skip. |

### Linking a prompt to generations

| # | Capability | Python | Ours | Verdict | Concrete change |
|---|---|---|---|---|---|
| L1 | Attributes used | `langfuse.observation.prompt.name` and `.version`, `_client/attributes.py:51-52` | Same constants, `src/Otel/LangfuseAttributes.php:40-42` | same | none |
| L2 | Only generation-like observations carry them | Set in `create_generation_attributes` for generation and embedding, `attributes.py:112-142`, `constants.py:17-20` | `isGenerationLike()` gate, `src/Tracing/SpanEncoder.php:55-72` | same | none |
| L3 | `prompt=` on start_observation, start_as_current_observation, `update()`, `update_current_generation()` | Takes a `PromptClient`, `client.py:497, 643, 1377`, `span.py:289, 830, 1088` | Scalars `promptName` / `promptVersion`, `src/Langfuse.php:108-109, 181-182` | differs-should-fix | Add `TextPrompt\|ChatPrompt\|null $prompt` to `startObservation`, `observe`, `updateCurrentObservation` and `Observation::update`, mapped to name and version. Keep the scalars as a PHP convenience, or deprecate them. |
| L4 | Fallback prompts never linked | `if prompt and not prompt.is_fallback`, `attributes.py:137-142`; `_utils/__init__.py:13-19` | Agent path: Context is forgotten on fallback, `src/LangfusePrompts.php:123-129`. Manual path: n/a (scalars). | same (agent) / missing (manual) | With L3, skip linking when `$prompt->isFallback`. |
| L5 | `propagate_attributes(prompt=...)` | Accepts a `PromptClient`, a mapping, or any object with `name`/`version`. Fallbacks are skipped (debug log). An empty name or non-int version is dropped with a warning. A digit-string version is coerced to int. Applied to every span started inside; an explicit prompt on the span wins (`span_processor.py:233-245`); the inner propagation overrides the outer. `propagation.py:127, 168-178, 347-361, 441-480, 786-787`; tests `tests/unit/test_propagate_attributes.py:3575-3800`. | missing. `propagateAttributes` has no `prompt` argument, `src/Langfuse.php:142-161`, `src/Tracing/PropagatedAttributes.php:27-35`. | missing | Add `TextPrompt\|ChatPrompt\|array\|null $prompt` to `propagateAttributes` and `PropagatedAttributes` (`promptName`, `promptVersion`), with Python's validation and warnings. Apply it at observation start only when the observation has no explicit prompt. Carry it through `QueuedTraceContext` like the other propagated keys (our stand-in for `as_baggage`). |
| L6 | Integration auto-link | OpenAI wrapper: `langfuse_prompt=` kwarg per call, `openai.py:297-310, 665-677`. LangChain: `metadata={"langfuse_prompt": ...}` on the chain, inherited by child LLM runs, `langchain/CallbackHandler.py:625-653, 1178-1209`. | laravel/ai: `LangfusePrompts::resolve()` inside `Agent::instructions()` publishes to Context. The listener reads it per failover attempt and stamps every generation of the run, `src/Listeners/TraceAgentInvocations.php:431-447, 138-139`. | differs-justified | laravel/ai has no per-call kwarg. Calling the prompt inside `instructions()` is the closest place to `langfuse_prompt=`. Keep it, with the new `getPrompt()` publishing a non-fallback prompt the same way. Callers who build the text elsewhere use L5. |
| L7 | Side channel hygiene | n/a. Python passes the object. | `Context::add(...)` (`src/LangfusePrompts.php:78-79`). Visible Context values are appended to **every log record** and dehydrated into **every queued job** dispatched later in the request. | differs-should-fix | Use `Context::addHidden` / `getHidden` / `forgetHidden`, as `QueuedTraceContext` already does (`src/Tracing/QueuedTraceContext.php:59-63`), or a scoped in-memory recorder. The prompt name then stops leaking into logs and job payloads. |
| L8 | Name without version | The type system forces both, since they come from a `PromptClient` | The facade accepts `promptName` without `promptVersion`, which Langfuse cannot link | differs-should-fix (minor) | Through L3 this disappears. For the scalars, drop the name with a warning when the version is missing, mirroring Python's propagation validation. |

## Prioritized change list

### Needed for parity of tracing

These change what reaches Langfuse on a trace, or whether a generation is linked to the right prompt version.

1. **Prompt objects with `isFallback`** (O1, O2, O3) plus **`getPrompt()` returning them** (F1). Every linking fix below depends on them.
2. **`prompt:` on `startObservation` / `observe` / `updateCurrentObservation` / `Observation::update`**, skipping fallbacks (L3, L4).
3. **`propagateAttributes(prompt: ...)`** with Python's validation, explicit-wins precedence and inner-overrides, carried into queued jobs (L5).
4. **Chat prompts** (F7, O8, O9). Today a chat prompt always falls back, so its generations are never linked. That breaks linking, not just authoring.
5. **`compile()` with Python's `TemplateParser`** (O5, O6, O7). Without it a managed prompt that uses `{{vars}}` sends unrendered braces to the model, and the traced input does not match what Python would send.
6. **`version` / `label` per call, and no label param by default** (F3, F4, F5, F6) plus the cache key (C2). Which version gets linked depends on these.
7. **Accept blank text** (V1). Today a blank prompt silently falls back and goes unlinked, where Python would link it.
8. **Hidden Context for the agent side channel** (L7), plus a **scoped binding** or no memo (C9).

### Nice to have

1. Per-call `cacheTtlSeconds`, with `0` meaning no cache and no stale value (F8, F9), and the Python env var name (C12).
2. `maxRetries` per call, clamped to `[0, 4]`, with a constant 1 s interval retrying any failure (F13, F14). Exact inner Fern retries with Retry-After as a stretch goal.
3. Request timeout from `langfuse.timeout` plus `fetchTimeoutSeconds` per call (F15). Small change, large effect on worst-case latency during an outage.
4. Throw when no fallback is given (F12), `InvalidArgumentException` on an empty name (F2), and `prompts.enabled=false` reshaped as a failed fetch (F17).
5. Refresh failure logged as a warning instead of reported (C7), and eviction on 404 (C8). Raise or document the stale ceiling (C4).
6. `createPrompt`, `updatePrompt` and `clearPromptCache` with generation-counter invalidation (A1, A2, C10, C11).
7. Log levels matching Python (F18). Drop a name-only prompt link (L8).
8. A laravel/ai adapter for chat prompts, for example `ChatPrompt::toLaravelAi(...)` splitting the system message into `instructions()` and the rest into `messages()`. This is the laravel/ai counterpart of `get_langchain_prompt` (O11).
