# Provider usage normalization

Type: research
Status: resolved
Blocked by:

## Question

How does `laravel/ai` 0.11.x fill `Laravel\Ai\Responses\Data\Usage` for OpenAI, Anthropic and Gemini? For each one: does `promptTokens` include `cacheReadInputTokens` (and cache writes), and does `completionTokens` include `reasoningTokens`? Separately, which `usage_details` keys do Langfuse v4.59.0's built-in model definitions price for those providers' current models? The goal is to know whether `LangfuseTracer::usageDetails()` double-counts anywhere and which keys it must emit for Langfuse to compute cost.

## Answer

Checked against `laravel/ai` v0.11.2 and Langfuse v4.59.0:

- `laravel/ai` keeps input disjoint for OpenAI/Azure, Anthropic and Gemini: `promptTokens` never includes cache reads or cache writes.
- Output is not disjoint everywhere. For OpenAI/Azure (Responses API), `completionTokens` includes `reasoningTokens`. For Gemini it excludes them. For Anthropic, thinking is inside `completionTokens` and `reasoningTokens` is always 0.
- Langfuse takes `langfuse.observation.usage_details` verbatim and prices each key separately. The buckets must be disjoint. A missing `total` is derived as the sum of all keys, and `total` is never priced for chat models. Unknown or unpriced keys are stored but add no cost.
- The default prices cover `input`, `input_cache_read`, `output` for all three providers, `input_cache_creation` for OpenAI and Anthropic, and `output_reasoning` for OpenAI and Gemini, priced at the output rate.
- Result: `usageDetails()` double-counts OpenAI reasoning in usage and cost. It also drops `cacheWriteInputTokens` for OpenAI and Anthropic, which undercounts. Gemini is correct.
- The package should emit `input`, `input_cache_read`, `input_cache_creation`, `output` and `output_reasoning`, with `output` equal to `completionTokens − reasoningTokens` except for Gemini. It should either omit `total` or send the sum of these buckets, and emit one alias per bucket.

Details, citations and the provider × field table: [../research/provider-usage-normalization.md](../research/provider-usage-normalization.md)
