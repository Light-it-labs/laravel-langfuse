# lightranet migration path

Type: research
Status: resolved
Blocked by: 07, 10

## Question

How does lightranet swap the code in Light-it-labs/lightranet PR #3004 for the package? Which call sites change, what happens to `llm_usage_logs`, and can both run side by side during the switch? Graduated from the map's "Not yet specified".

## Answer

Read from `gh pr diff 3004` (branch `feature/no-task/langfuse-otel-tracing`, base `develop`, state **open**).

**There is no side-by-side phase.** The PR was never merged, so the in-app tracer never shipped. The migration reworks the PR itself before merge.

1. **Delete the in-app copy.** Remove these, all of which now live in the package:
   - `src/Shared/App/Integrations/Langfuse/**`: connector, tracer, prompts, listener, `Otel/*`, requests, job;
   - their tests: `tests/Feature/Shared/Langfuse/*`, `tests/Unit/Shared/Integrations/Langfuse/OtelEncodingTest.php`;
   - the `scoped(LangfuseTracer::class)` binding in `AppServiceProvider`;
   - the `Event::subscribe(TraceAgentPrompts::class)` in `EventServiceProvider`.

   The package's service provider does both of the last two.
2. **Install the package** with `composer require lightit/laravel-langfuse` from the private VCS repository, which depends on the distribution decision.
3. **Config.** The `services.langfuse.*` block moves to the package's `config/langfuse.php`:
   - `LANGFUSE_ENABLED` becomes `LANGFUSE_TRACING_ENABLED`;
   - `LANGFUSE_QUEUE` only matters with `LANGFUSE_EXPORT=queue`;
   - the prompt names (`evaluation_name`, `report_name`) are lightranet's own and stay in `services.php`, for example as `services.interview_it_ai.prompts`.
4. **Call sites.** The two actions (`GenerateAiInterviewEvaluationDraftAction`, `GenerateAiInterviewReportDraftAction`) replace `startTrace`/`endTrace`/`failTrace` with:

   ```php
   return Langfuse::propagateAttributes(
       fn () => Langfuse::observe(LlmFeature::Evaluation->value, fn () => $this->draft(...)),
       userId: (string) $user->id,
       sessionId: self::SESSION_PREFIX . $interview->id,
       tags: [LlmFeature::Evaluation->value],
   );
   ```

   - Drop the explicit `input: $prompt` and `endTrace(json_encode($draft))`. Explicit input is always sent (wrapper W5), while the agent observation already carries the prompt, and the wrapper's output is the return value, and both are gated by content capture. The transcript then leaves only when capture is on.
   - `LangfuseTracer`/`LangfusePrompts` constructor injections become `Lightit\Langfuse\LangfusePrompts` (same API). The tracer injection disappears.
5. **Agents.** `InterviewEvaluationAgent`/`InterviewReportAgent` keep `instructions()` → `LangfusePrompts::resolve($name, XInstructions::fallback())`, with the namespace changed.
6. **`llm_usage_logs` stays.** It is lightranet's own per-user accounting and is independent of Langfuse. The PR's migration (cache-read and reasoning columns) and `RecordLlmUsageAction` stay as they are. Known wrinkle: for OpenAI, `output_tokens` includes reasoning, so `output_reasoning_tokens` overlaps it. The default provider is Gemini, where it doesn't. That is the app's own concern; note it in the PR.
7. **Flag for the human:** the PR's `config/services.php` defaults `LANGFUSE_CAPTURE_CONTENT` to **true**, and the prompt is an interview transcript. With the package that default becomes false unless lightranet sets the env. Whether interview transcripts may go to Langfuse is a compliance call, not ours.

Prerequisites: the package passes the [pilot acceptance plan](15-pilot-acceptance-plan.md), and a tagged release is installable (distribution).

**Addendum (2026-10-16): laravel/ai 1.x.**
- The SDK requires `laravel/ai ^1.2`, and lightranet's develop is on 0.11.0, so the migration includes that upgrade.
- lightranet's own code reads the 0.x `Usage` fields: `RecordLlmUsageAction` uses `promptTokens`, `completionTokens`, `cacheReadInputTokens` and `reasoningTokens`. These become `TextUsage`'s `inputTokens` and `outputTokens` (totals) plus the subsets, so `llm_usage_logs` needs its mapping adjusted.
- `ConversationStore` implementations, if lightranet has any, changed signature too.
