# Provider usage normalization

Research for [issue 03](../issues/03-provider-usage-normalization.md). Primary sources only:

- `laravel/ai` **v0.11.2**, as installed in `vendor/laravel/ai` (`vendor/composer/installed.json`). Paths below are relative to `vendor/laravel/ai/src/`.
- Langfuse at tag **`v4.59.0`** (commit `3aa29f7b41e3e007ab1efd2856ffca50ee7a9006`, 2026-10-14), github.com/langfuse/langfuse. Paths below are relative to the repo root.
- Provider docs: Anthropic prompt caching (platform.claude.com), OpenAI reasoning and prompt-caching guides (developers.openai.com), Gemini `GenerateContent` API reference (ai.google.dev/api/generate-content), and Langfuse token and cost tracking docs (langfuse.com/docs/observability/features/token-and-cost-tracking). All fetched 2026-10-15.

## Short answer

- `laravel/ai` normalizes **input** to disjoint buckets for all three providers: `promptTokens` never includes cache reads or cache writes.
- It does **not** normalize **output**. For OpenAI, `completionTokens` includes `reasoningTokens`. For Gemini it excludes them. For Anthropic, `reasoningTokens` is always 0 and thinking is inside `completionTokens`.
- Langfuse prices each `usage_details` key on its own and sums the results. It expects disjoint buckets, and current OpenAI and Gemini models price `output_reasoning` at the output rate.
- Result: the current `usageDetails()` **double-counts OpenAI reasoning** (usage and cost) and **drops cache writes** for OpenAI and Anthropic (undercounting usage and cost). Gemini is correct.

## Part A: how laravel/ai fills `Usage`

`Responses/Data/Usage.php` holds five ints: `promptTokens`, `completionTokens`, `cacheWriteInputTokens`, `cacheReadInputTokens`, `reasoningTokens`. `Usage::add()` sums them field by field (lines 21-30), so multi-step totals (`Gateway/TextGenerationLoop.php:284`, `:653`; `Streaming/Events/StreamEnd.php:29`) keep each provider's semantics.

Gateway wiring: `AiManager.php:288` (`AnthropicGateway`), `:355` (`GeminiGateway`), `:411` (`OpenAiGateway`). `Gateway/AzureOpenAi/AzureOpenAiGateway.php:23,44` reuses OpenAI's `ParsesTextResponses` trait, so **Azure OpenAI has the same semantics as OpenAI**. No other provider uses the Anthropic or Gemini parsers.

### OpenAI (and Azure OpenAI)

- The gateway calls the **Responses API**, not Chat Completions: `post('responses', ...)` in `Gateway/OpenAi/Concerns/HandlesTextSteps.php:31,63`.
- `Gateway/OpenAi/Concerns/ParsesTextResponses.php:135-149`:
  - `promptTokens = input_tokens - input_tokens_details.cached_tokens - input_tokens_details.cache_write_tokens`
  - `completionTokens = output_tokens`
  - `cacheWriteInputTokens = input_tokens_details.cache_write_tokens`
  - `cacheReadInputTokens = input_tokens_details.cached_tokens`
  - `reasoningTokens = output_tokens_details.reasoning_tokens`
- Streaming takes the same path. `Gateway/OpenAi/Concerns/HandlesTextGeneration.php:290-296` calls `extractUsage()` on the `response.completed` payload.
- Provider docs:
  - The prompt-caching guide's cost code computes `ordinaryInputTokens = inputTokens - cachedTokens - cacheWriteTokens`, which means `input_tokens` **includes** cached and cache-write tokens. The guide also says cache writes are billed at a cache-write rate, not as an additive fee ("input tokens use the uncached-input, cached-input, or cache-write rate").
  - The reasoning guide says reasoning tokens "are billed as output tokens". Its example usage object has `output_tokens: 1186`, `reasoning_tokens: 1024` and `total_tokens: 1261 = 75 + 1186`, so reasoning is a **subset** of `output_tokens`.
- Answers:
  - Does `promptTokens` include cache reads? **No** (subtracted).
  - Does it include cache writes? **No** (subtracted; reported in `cacheWriteInputTokens`).
  - Does `completionTokens` include `reasoningTokens`? **Yes.**

### Anthropic

- Non-streaming: `Gateway/Anthropic/Concerns/ParsesTextResponses.php:173-183`:
  - `promptTokens = input_tokens`
  - `completionTokens = output_tokens`
  - `cacheWriteInputTokens = cache_creation_input_tokens`
  - `cacheReadInputTokens = cache_read_input_tokens`
  - `reasoningTokens` is not set (default 0).
- Streaming: `Gateway/Anthropic/Concerns/HandlesTextStreaming.php:102-108` reads input, cache-creation and cache-read counts from `message_start`. Lines 324-333 build `Usage` from those values plus `output_tokens` from `message_delta`. Same mapping.
- The `cache_creation.ephemeral_5m_input_tokens` / `ephemeral_1h_input_tokens` breakdown is **not read** anywhere in `laravel/ai`.
- Provider docs (prompt caching): `input_tokens` is the "Number of input tokens which were not read from or used to create a cache (that is, tokens after the last cache breakpoint)". The docs give `total_input_tokens = cache_read_input_tokens + cache_creation_input_tokens + input_tokens`. `cache_creation_input_tokens` equals the sum of the `cache_creation` TTL object. 5-minute writes are billed at 1.25x base input and 1-hour writes at 2x. Anthropic's usage object has no separate thinking counter; extended-thinking tokens are billed as output and arrive inside `output_tokens`.
- Answers:
  - Does `promptTokens` include cache reads? **No.**
  - Does it include cache writes? **No** (separate in `cacheWriteInputTokens`).
  - Does `completionTokens` include `reasoningTokens`? Thinking tokens are inside `completionTokens`; `reasoningTokens` is always **0**.

### Gemini

- `Gateway/Gemini/Concerns/ParsesTextResponses.php:204-218`:
  - `promptTokens = promptTokenCount - cachedContentTokenCount`
  - `completionTokens = candidatesTokenCount`
  - `cacheWriteInputTokens = 0`
  - `cacheReadInputTokens = cachedContentTokenCount`
  - `reasoningTokens = thoughtsTokenCount`
- Streaming: `Gateway/Gemini/Concerns/HandlesTextStreaming.php:157-158` uses the same `extractUsage()`.
- `toolUsePromptTokenCount` is ignored.
- Provider docs (`GenerateContent` reference):
  - `promptTokenCount`: "When `cachedContent` is set, this is still the total effective prompt size". It includes the cached tokens.
  - `totalTokenCount` is "prompt + tool-use prompt + thoughts + response candidates", so `thoughtsTokenCount` is **separate** from `candidatesTokenCount`.
  - The thinking guide says response pricing "is the sum of output tokens and thinking tokens".
- Answers:
  - Does `promptTokens` include cache reads? **No** (subtracted).
  - Cache writes? Not reported (implicit caching has no write charge in the usage object).
  - Does `completionTokens` include `reasoningTokens`? **No.**
  - The comment on `usageDetails()` is accurate for Gemini only. Gemini usage that includes built-in tool prompts (`toolUsePromptTokenCount`) is undercounted by `laravel/ai` itself.

### Side note: other gateways are not uniform

Outside the ticket's three providers, `Gateway/Groq/Concerns/ParsesTextResponses.php:77-82` and `Gateway/OpenAiCompatible/Concerns/ParsesTextResponses.php:75-80` keep `promptTokens = prompt_tokens`, which **includes** cached tokens, and also report `cacheReadInputTokens`. Other gateways subtract the cache:

- DeepSeek: `Gateway/DeepSeek/Concerns/ParsesTextResponses.php:85-90`
- xAI: `Gateway/Xai/Concerns/ParsesTextResponses.php:122-133`
- OpenRouter: `Gateway/OpenRouter/Concerns/ParsesTextResponses.php:96-107`

All OpenAI-shaped gateways keep reasoning inside `completionTokens`. So "disjoint input" is not a `laravel/ai`-wide contract; it holds for OpenAI, Azure, Anthropic, Gemini, DeepSeek, xAI and OpenRouter.

## Part B: what Langfuse v4.59.0 expects

### Ingestion: the package's attribute is taken verbatim

`packages/shared/src/server/otel/OtelIngestionProcessor.ts:2997-3007` (`extractUsageDetails`): if the span carries `langfuse.observation.usage_details` (`packages/shared/src/server/otel/attributes.ts:26`), its JSON object is returned **as-is**. Langfuse applies no subtraction or renaming to it.

The normalization Langfuse does apply to *other* instrumentations shows its convention. In the generic GenAI path (lines 3318-3381), input becomes `input - cache_read - cache_creation`, and output becomes `output - reasoning - audio`. The comment says reasoning is "included in the emitted output token count and are therefore subtracted from output below to avoid double counting".

### Langfuse docs: buckets must be disjoint

The token and cost tracking docs say Langfuse "treats every key in `usage_details` as a separate, non-overlapping bucket: each token must be counted in exactly one key". `input` excludes `input_*` values and `output` excludes `output_*` values. "If buckets overlap, usage and inferred cost will be counted double." `total` "is the sum of the buckets, not a bucket itself". Usage types "must match exactly with the keys in the `usage_details` object".

### Cost calculation

`worker/src/services/IngestionService/index.ts`:

- **`total`**: if the provided object has no `total`, Langfuse derives it as the sum of **all** provided values, including unknown keys (lines 1602-1608). If `total` is provided, Langfuse keeps it. When the bucket sum exceeds the provided total by more than 1%, Langfuse only records a metric and a debug log (`warnOnUsageTotalMismatch`, lines 1641-1694); it never corrects the values.
- **Per-key pricing** (`calculateUsageCosts`, lines 1696-1770): for every usage key, Langfuse looks up the price with the identical `usageType` (line 1739 onward). Cost for that key is `price * units`, and total cost is the sum of per-key costs. The only fallback: `input_cache_creation_5m` / `_1h` without a price use the aggregate `cache_creation_input_tokens` or `input_cache_creation` price (lines 166-173, 1740-1745).
- **Unknown keys, or keys with no price**: they are stored in `usage_details` and count toward the derived `total`, but they add **no cost**. Langfuse does not reject them.
- `total` gets a cost only if the model prices a `total` key. In `default-model-prices.json`, only legacy completion and embedding models do (`text-davinci-*`, `text-embedding-*`, `textembedding-gecko*`). No current chat model does.
- If any `cost_details` are provided, Langfuse skips computed cost entirely (lines 1709-1733).
- **Tier selection** (`packages/shared/src/server/pricing-tiers/matcher.ts:38-50`, `matchPricingTier` at line 116): a `usageDetailPattern` condition sums all usage keys whose name matches the regex. Two consequences:
  - Emitting **duplicate alias keys** (for example both `input_cache_read` and `input_cached_tokens`) would double the tier sum and the cost.
  - Emitting `input` + `input_cache_read` (+ `input_cache_creation`) gives the full prompt size, which is what the >200K and >272K tiers need.

### Default model definitions

The seed is `worker/src/constants/default-model-prices.json` (179 models). Each model has `pricingTiers[]`, and each tier has `prices{usageType: perTokenUSD}`. The contributor reference `.agents/skills/add-model-price/references/provider-usage-key-matrix.md` lists the required aliases per provider. Default-tier key sets for current models:

| Provider | Example entries (line in json) | Priced keys (default tier) |
| --- | --- | --- |
| OpenAI reasoning (gpt-5.x, o3, o4-mini) | `o3` (2703), `gpt-5` (3569), `gpt-5.4` (5561), `gpt-5.6-sol` (6577) | `input`, `output`; cache read: `input_cached_tokens`, `input_cache_read`, `cache_read_input_tokens`; cache write: `input_cache_creation`, `cache_write_tokens`, `input_cache_write_tokens`; reasoning: `output_reasoning`, `output_reasoning_tokens`, `reasoning_tokens` (**priced equal to `output`**) |
| OpenAI non-reasoning (gpt-4o, gpt-4.1) | `gpt-4o` (first entry) | same without the reasoning family |
| Anthropic Claude 4.x | `claude-haiku-4-5-20251001` (4140), `claude-sonnet-4-6` (4379), `claude-opus-4-8` (4472) | `input`, `input_tokens`; `output`, `output_tokens`; cache write: `input_cache_creation`, `cache_creation_input_tokens` (5-minute rate, 1.25x), `input_cache_creation_5m`, `input_cache_creation_1h`; cache read: `input_cache_read`, `input_cached_tokens`, `cache_read_input_tokens`. **No reasoning key.** |
| Gemini 2.5 / 3.x | `gemini-2.5-flash` (3399), `gemini-2.5-pro` (4890), `gemini-3.1-pro-preview` (5106) | `input`, `input_text`, `input_modality_1`, `prompt_token_count`, `promptTokenCount`; `output`, `output_text`, `output_modality_1`, `candidates_token_count`, `candidatesTokenCount`; cache read: `input_cached_tokens`, `input_cache_read`, `cached_content_token_count`; reasoning: `output_reasoning`, `output_reasoning_tokens`, `thoughts_token_count`, `thoughtsTokenCount` (**priced equal to `output`**). No cache-write key. |

Non-default tiers:

- OpenAI: `service_tier` fast/priority/flex. gpt-5.4+ add "Large Context (>272K)" with `usageDetailPattern: (input|cache_write)`.
- Gemini Pro: "Large Context" with `usageDetailPattern: (input|prompt|cached) > 200000`, plus `service_tier` priority.
- `claude-opus-4-8`: `speed: fast`.

In the default tiers, `input_cache_read` and `input_cache_creation` are priced for OpenAI and Anthropic, `output_reasoning` is priced for OpenAI and Gemini, and `input` / `output` are priced for all three. So the package can use the same key names for all three providers.

## Does the current `usageDetails()` double-count?

`src/LangfuseTracer.php:321-333` emits:

- `input = promptTokens`
- `input_cache_read = cacheReadInputTokens`
- `output = completionTokens`
- `output_reasoning = reasoningTokens`
- `total` = sum of those four

It never emits `cacheWriteInputTokens`.

- **OpenAI / Azure: yes, it double-counts.** `output` already contains the reasoning tokens, and `output_reasoning` is priced at the output rate. Worked example from the OpenAI reasoning guide: `output_tokens 1186`, `reasoning_tokens 1024`. The package emits `output: 1186` and `output_reasoning: 1024`, so Langfuse bills 2210 output tokens instead of 1186, and `total` is too high by 1024. Cache writes (`input_tokens_details.cache_write_tokens`) are also dropped, so that input goes unbilled. The cache-write rate is the input rate, or 1.25x for gpt-5.6+.
- **Anthropic: no double count, but it undercounts.** `reasoningTokens` is 0. `cache_creation_input_tokens` is dropped from both `usage_details` and `total`, so cache-write cost (1.25x input) is missing. In the docs example with 248 write tokens, those tokens and their cost never reach Langfuse.
- **Gemini: correct.** All four buckets are disjoint and use priced keys. Cache writes are not reported. Tool-use prompt tokens are lost upstream in `laravel/ai`.

## Summary table

"laravel/ai reports" describes the `Usage` field in terms of the provider's raw counters. "Langfuse expects" lists the priced key and its semantics. In the "package should emit" column, ✗ marks a current bug.

| Provider | Field | laravel/ai reports | Langfuse expects | Package should emit |
| --- | --- | --- | --- | --- |
| OpenAI / Azure | uncached input | `promptTokens` = `input_tokens − cached − cache_write` | `input`, exclusive of cache | `input: promptTokens` (already right) |
| OpenAI / Azure | cache read | `cacheReadInputTokens` = `input_tokens_details.cached_tokens` | `input_cache_read` | `input_cache_read: cacheReadInputTokens` (already right) |
| OpenAI / Azure | cache write | `cacheWriteInputTokens` = `input_tokens_details.cache_write_tokens` | `input_cache_creation` (priced at input rate or 1.25x) | `input_cache_creation: cacheWriteInputTokens` ✗ missing today |
| OpenAI / Azure | output | `completionTokens` = `output_tokens`, **includes reasoning** | `output`, exclusive of reasoning | `output: completionTokens − reasoningTokens` ✗ today sends inclusive |
| OpenAI / Azure | reasoning | `reasoningTokens` = `output_tokens_details.reasoning_tokens` | `output_reasoning` (priced = output) | `output_reasoning: reasoningTokens` |
| Anthropic | uncached input | `promptTokens` = `input_tokens` (already excludes cache) | `input` | `input: promptTokens` (already right) |
| Anthropic | cache read | `cacheReadInputTokens` = `cache_read_input_tokens` | `input_cache_read` | `input_cache_read: cacheReadInputTokens` (already right) |
| Anthropic | cache write | `cacheWriteInputTokens` = `cache_creation_input_tokens` (TTL split not read) | `input_cache_creation` (5-minute rate; 1-hour writes need `input_cache_creation_1h`, which laravel/ai cannot supply) | `input_cache_creation: cacheWriteInputTokens` ✗ missing today |
| Anthropic | output | `completionTokens` = `output_tokens`, thinking included, no separate counter | `output` (no reasoning price) | `output: completionTokens`; `output_reasoning` is always 0 |
| Gemini | uncached input | `promptTokens` = `promptTokenCount − cachedContentTokenCount` | `input` | `input: promptTokens` (already right) |
| Gemini | cache read | `cacheReadInputTokens` = `cachedContentTokenCount` | `input_cache_read` | `input_cache_read: cacheReadInputTokens` (already right) |
| Gemini | cache write | always 0 | not priced | `input_cache_creation: 0` (harmless) or omit |
| Gemini | output | `completionTokens` = `candidatesTokenCount`, **excludes thoughts** | `output` | `output: completionTokens` (already right) |
| Gemini | reasoning | `reasoningTokens` = `thoughtsTokenCount` | `output_reasoning` (priced = output) | `output_reasoning: reasoningTokens` (already right) |
| all | total | n/a | `total` = sum of buckets, never priced for chat models, derived if omitted | Omit `total` and let Langfuse derive it, or set it to the sum of the emitted disjoint buckets |

### Implications for the fix (input for the spec, not a decision)

- The output rule depends on the provider. The tracer already receives the provider name in `openGeneration()` (`src/LangfuseTracer.php:128-162`, stored as `gen_ai.system`), so `closeGeneration()` can branch on it.
- A rule that works for every gateway inspected: subtract `reasoningTokens` from `completionTokens` for every provider except Gemini. Anthropic is unaffected because its reasoning is 0.
- Use one alias per bucket (`input`, `input_cache_read`, `input_cache_creation`, `output`, `output_reasoning`). Emitting several aliases of the same bucket would double cost and tier sums.
- `tests/Feature/LangfuseTracerTest.php:274-283` pins the current four-key-plus-`total` shape. It needs updating together with the fix.
