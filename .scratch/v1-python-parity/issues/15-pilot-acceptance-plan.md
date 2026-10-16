# Pilot acceptance plan

Type: grilling
Status: resolved
Blocked by: 06, 07, 08, 09, 10, 11

## Question

Which scenarios must the local pilot pass before lightranet adopts the package, and what counts as a pass? Graduated from the map's "Not yet specified" once the trace shape and the wrapper API were decided.

## Answer

The pilot runs `../laravel-langfuse-pilot` against `docker/langfuse` (4.59.0). Every scenario is an Artisan command or a route in the pilot. Every check reads back through `/api/public/v2/observations` and is also eyeballed in the UI. Prompts are synthetic only. Real providers are used where the scenario needs real usage and cost. `laravel/ai`'s fake gateway is used where a real provider can't be forced into the state, which applies to failover and abandoned streams.

**What every scenario must show unless it says otherwise**
- The hierarchy and names from [Trace shape](06-trace-shape-in-langfuse.md).
- Usage keys from [Usage details mapping](09-usage-details-mapping.md), and a non-empty cost for known models.
- No exception reaching the application.
- No unmasked content when capture is off.

| # | Scenario | Pass when |
|---|---|---|
| 1 | `prompt()` on OpenAI, Anthropic and Gemini, no wrapper | One trace per call, named after the agent: `agent` → `generation`. Cost is computed. On a reasoning model, `output` excludes reasoning. |
| 2 | Tool loop (one tool, two steps) | One generation per step, plus a `tool` sibling with arguments and result. Step input grows with the tool round-trip. |
| 3 | Agent called as a tool | The sub-agent is an `agent` nested under its `tool`, in the parent's trace. |
| 4 | Failover (fake gateway: first provider throws `RateLimitedException`) | Two generations under one agent. The first is at ERROR with `failed_over=true`, and the second succeeds. |
| 5 | `stream()` consumed to the end, on each provider | Same shape as #1, with per-step usage. |
| 6 | `stream()` abandoned after the first chunk | The agent and the open generation end at WARNING with `"Not ended before the request finished"`. |
| 7 | `observe` + `propagateAttributes`, with nested `observe` and two agent calls | One trace. The wrapper is the root, and both agents nest under it. `user.id`, `session.id`, tags and metadata are on every observation. A closure that throws gives ERROR and the exception is rethrown. |
| 8 | A stream returned from an `observe` closure in a controller | The agent nests under the wrapper, and the wrapper ends after the stream is consumed. |
| 9 | Queued agent dispatched inside an open observation (database queue, `queue:work`) | The worker's agent nests under the dispatching observation, in the same trace, with propagated attributes. Dispatched outside any observation, it gets its own trace. |
| 10 | Tool approval pause, then resume | Two traces. The first is marked `awaiting_approval`. Both share `session.id` = `conversationId`. |
| 11 | Content capture off (default), then on | Off: no input, output or messages anywhere, while structure, usage and cost remain. On: the full messages, with the system prompt first. |
| 12 | Mask that redacts, then a mask that throws | The redacted values appear. A throwing mask gives the fallback string in each field and a log line without data. |
| 13 | `LANGFUSE_SAMPLE_RATE=0`, `=1` and `=0.5` over 20 traces | 0 sends nothing, 1 sends everything, and 0.5 matches the trace-id formula exactly. |
| 14 | `LANGFUSE_TRACING_ENABLED=false`, then keys missing | Nothing is sent, the app works, and prompt management still works. |
| 15 | Langfuse stopped (`docker compose stop langfuse-web`) | The app's responses are unaffected, with one warning per failed export. |
| 16 | Long job: 600 tool calls, or one call per second for 12 s | Exports happen mid-run (by count and by interval), with no observation lost. |
| 17 | Octane (FrankenPHP): two sequential requests with different `user.id` | No state leaks between requests, and the deferred export works. |
| 18 | Prompt management | The prompt is fetched and linked on each generation (name and version). With Langfuse down it falls back without error. |
| 19 | `LANGFUSE_EXPORT=queue` | Same results as #1 and #2 through `ExportTracesJob`. |
| 20 | Differential parity with the Python SDK ([oracle](14-python-parity-test-oracle.md)) | The same synthetic manual scenario run through both SDKs reads back identically, after normalising ids, timestamps and SDK identity. |

**Exit criterion:** all 20 pass on one run, recorded in the pilot's README with trace URLs. lightranet's migration starts only after that.
