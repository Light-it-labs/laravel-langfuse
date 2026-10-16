# Usage details mapping

Type: grilling
Status: resolved
Blocked by: 03

## Question

Given how each provider's usage is normalized, which `usage_details` keys and values does the package emit per provider, so that Langfuse's model definitions price every generation exactly once? This includes whether to send `total` at all, how cache writes are reported, and what happens for a provider or model Langfuse has no definition for.

## Answer

Settled by [Provider usage normalization](03-provider-usage-normalization.md) and Langfuse's own rule that every key is a disjoint bucket. There was no design choice left to grill.

Every generation emits `langfuse.observation.usage_details` as JSON with one alias per bucket:

| Key | Value |
|---|---|
| `input` | `promptTokens` |
| `input_cache_read` | `cacheReadInputTokens` |
| `input_cache_creation` | `cacheWriteInputTokens` |
| `output` | `completionTokens − reasoningTokens`, except Gemini, where `completionTokens` already excludes thoughts |
| `output_reasoning` | `reasoningTokens` |

- **Zero values are omitted.**
- **`total` is never sent.** Langfuse derives it from the buckets.
- **`cost_details` is never sent.** Langfuse prices from its model definitions, and sending costs would switch that off.
- **The Gemini exception is keyed on the gateway** (`GeminiGateway`), not on a provider name string. Clamp `output` at 0.
- **Anthropic needs no special case.** Its `reasoningTokens` is always 0, so subtracting is a no-op.
- **Anthropic's 1-hour cache writes are priced at the 5-minute rate.** `laravel/ai` doesn't expose the TTL split. This is a known limitation, worth an upstream issue.
- **Per step.** Usage comes from each step's `StepCompleted->response->usage`, so each generation is priced once. The agent observation carries no usage, so nothing is double-counted when Langfuse aggregates.
- **Unknown model.** Usage is still stored and cost stays empty until someone adds the model definition by hand. This is acceptable, since model sync is out of scope.
- **Tests.** `tests/Feature/LangfuseTracerTest.php` pins the old shape (four keys plus `total`) and changes along with this.

**Revised for laravel/ai 1.x (2026-10-16).**
- The SDK targets `laravel/ai ^1.2`. Its `TextUsage` reports every provider the same way: `inputTokens` and `outputTokens` are totals, and `cacheReadInputTokens`, `cacheWriteInputTokens` and `reasoningTokens` are documented subsets of them (null when unreported). Gemini's gateway adds thoughts into the output total; Anthropic's adds cache reads and writes into the input total.
- The mapping is therefore uniform, and the Gemini special case is gone:

  | Key | Value |
  |---|---|
  | `input` | `inputTokens − cacheRead − cacheWrite` |
  | `input_cache_read` | `cacheReadInputTokens` |
  | `input_cache_creation` | `cacheWriteInputTokens` |
  | `output` | `outputTokens − reasoning` |
  | `output_reasoning` | `reasoningTokens` |

- Zeros are still omitted, and no `total` or `cost_details` is sent. Anthropic's thinking tokens are now reported as `reasoningTokens`.
- A probe on 1.2.3 confirmed the agent event lifecycle from [ticket 02](02-laravel-ai-invocation-lifecycle.md) is unchanged: same events, same order, shared invocation ids, lazy streams. One change: 1.x mints conversation ids itself (UUIDv7).

**Superseded in part (2026-10-16):** see [the consolidated parity decisions](../research/parity-consolidated.md#decisions-taken-by-the-user-2026-10-16): generation input, name and usage keys now follow the Python SDK exactly.
