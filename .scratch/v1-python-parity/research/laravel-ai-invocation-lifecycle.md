# laravel/ai invocation lifecycle (v0.11.2)

Research for [issue 02](../issues/02-laravel-ai-invocation-lifecycle.md). The primary source is the installed package: `laravel/ai` **v0.11.2** (`composer.lock`, `vendor/composer/installed.json`), on `laravel/framework` v13.36.0. All paths below are relative to `vendor/laravel/ai/src/` unless they start with `src/` (this package) or `vendor/`.

Claims about ordering and ids were also confirmed with a throwaway probe under the fake gateway (`FakeTextGateway` is a `StepTextGateway`, so it runs the real `TextGenerationLoop` and `RunContext`; `Gateway/FakeTextGateway.php:30`). The probe output appears in the [appendix](#appendix-probe-output).

## 1. Agent events: what fires, where, and what it carries

Every agent event lives in `Events/`. Only the classes below concern agents; the rest (`Generating*`/`*Generated`, `*Store*`, `*File*`, `Rerank*`) cover non-agent surfaces, which the map puts out of scope.

| Event | Dispatched at | Payload |
|---|---|---|
| `PromptingAgent` | `Providers/Concerns/GeneratesText.php:62`, inside the middleware pipeline's terminal closure. It runs **after** agent middleware and **before** `instructions()`, tools and schema are resolved (lines 74-81). | `invocationId`, `prompt: AgentPrompt` (`Events/PromptingAgent.php:9-12`) |
| `StreamingAgent extends PromptingAgent` | `Providers/Concerns/StreamsText.php:79`, inside the stream generator. It fires **lazily**, on the first iteration, not when `stream()` is called. | same as `PromptingAgent` (`Events/StreamingAgent.php:5`) |
| `AgentPrompted` | `GeneratesText.php:116-118`, after the pipeline returns | `invocationId`, `prompt` (the post-middleware prompt), `response: AgentResponse\|StreamedAgentResponse` (`Events/AgentPrompted.php:11-15`) |
| `AgentStreamed extends AgentPrompted` | `StreamsText.php:120-123`, from a `then()` callback that `StreamableAgentResponse::getIterator()` runs once the stream is fully consumed (`Responses/StreamableAgentResponse.php:193-195`) | same as `AgentPrompted` (`Events/AgentStreamed.php:5`) |
| `AgentFailed` | `GeneratesText.php:215-217` via `recordAgentFailure()`, called from `GeneratesText.php:111` and `StreamsText.php:104,115`. It is **suppressed** when the exception is a `FailoverableException` and the attempt is not the last one (`GeneratesText.php:209-213`). | `invocationId`, `prompt`, `exception` (`Events/AgentFailed.php:10-14`) |
| `AgentFailedOver extends ProviderFailedOver` | `Promptable.php:332-337`, from `withModelFailover()` (`Promptable.php:280-284`) and from the multi-provider stream loop (`Promptable.php:178-186`). It fires only for non-final attempts. | `invocationId`, `agent`, `provider` (the provider that **failed**), `model`, `exception` (`Events/AgentFailedOver.php:11-16`) |
| `StartingStep` | `Gateway/RunContext.php:35`, called from `Gateway/TextGenerationLoop.php:115` (generate) and `:239` (stream) | `invocationId`, `stepNumber` (0-based), `agent`, `provider`, `model` (requested), `isFinalStep`, `messages: Message[]`, `options: ?TextGenerationOptions` (`Events/StartingStep.php:17-26`) |
| `StepCompleted` | `RunContext.php:46`, from `TextGenerationLoop.php:137` / `:282` | `invocationId`, `stepNumber`, `agent`, `provider`, `model` (requested), `isFinalStep`, `response: StepResponse`, `time` (ms of provider wall time) (`Events/StepCompleted.php:15-24`) |
| `StepFailed` | `RunContext.php:57`, from `TextGenerationLoop.php:132` / `:268` (the provider threw) and `:277` (a stream ended without a `StepResponse`, wrapped as `StreamErrorException`) | the same as `StepCompleted`, with `exception` in place of `response` (`Events/StepFailed.php:15-24`) |
| `InvokingTool` | `RunContext.php:70`, from `Gateway/Concerns/InvokesTools.php:30` | `invocationId`, `toolInvocationId`, `agent`, `tool`, `arguments` (`Events/InvokingTool.php:13-19`) |
| `ToolInvoked` | `RunContext.php:82`, from `InvokesTools.php:46` | the same, plus `result` (mixed) and `time` (ms) (`Events/ToolInvoked.php:14-22`) |
| `ToolFailed` | `RunContext.php:94`, from `InvokesTools.php:41`. A handler's `ValidationException` is turned into a result and is **not** a failure (`InvokesTools.php:37-39`). | the same, plus `exception` and `time` (`Events/ToolFailed.php:15-23`) |
| `ToolApprovalRequested` | `GeneratesText.php:120-128`, `StreamsText.php:125-133`, after `AgentPrompted`/`AgentStreamed`, when the run paused | `invocationId`, `agent`, `pendingApprovals`, `conversationId`, `conversationUser` (`Events/ToolApprovalRequested.php:14-20`) |
| `ToolApprovalResolved` | `GeneratesText.php:130-138`, `StreamsText.php:135-143`, when a run resumed from approval decisions | `invocationId`, `agent`, `toolResults`, `conversationId`, `conversationUser` (`Events/ToolApprovalResolved.php:14-20`) |

`ProviderFailedOver` itself is only dispatched by non-agent surfaces (image, audio, embeddings and others, e.g. `PendingResponses/PendingImageGeneration.php:139`). There is no event for queueing an agent, for individual stream chunks, or for the conversation store.

**No agent event fires at queue-dispatch time.** `queue()` only records a prompt when faked and dispatches `InvokeAgent` (`Promptable.php:200-211`).

### Order for one run

Non-streamed, from the probe:
`PromptingAgent → (StartingStep → StepCompleted|StepFailed → [InvokingTool → ToolInvoked|ToolFailed]*)* → AgentPrompted|AgentFailed → [ToolApprovalRequested] → [ToolApprovalResolved]`.

When the run resumes from approval decisions, the approved tools execute (`InvokingTool`/`ToolInvoked`) **before** the first `StartingStep` (`TextGenerationLoop.php:87-104`, `:463-481`).

### `AgentPrompt` (carried by Prompting/Streaming/Prompted/Failed)

`prompt` (text), `provider`, `model`, `approvalDecisions` (`Prompts/Prompt.php:10-15`), plus `agent`, `attachments` (Collection), `timeout`, `invocationId`, `parentInvocationId`, `parentToolInvocationId` and a protected `isFinalAttempt` with an `@internal` accessor (`Prompts/AgentPrompt.php:13-52, 127-130`). On an approval continuation `prompt` is `''` (`Promptable.php:218-225`).

## 2. How `invocationId` behaves

The id is generated once per public call as a UUIDv7: `Promptable.php:66` (`prompt()`) and `Promptable.php:130` (`stream()`). It is threaded into every `AgentPrompt` (`Promptable.php:81, 140, 163`). The provider falls back to its own UUIDv7 only when the prompt carries none (`GeneratesText.php:50`, `StreamsText.php:33`). It is also exposed on the result: `AgentResponse::$invocationId` (`Responses/AgentResponse.php:13`) and `StreamableAgentResponse::$invocationId` (`Responses/StreamableAgentResponse.php:47`).

| Scenario | Same id or new? | Evidence |
|---|---|---|
| **(a) Failover** to another provider | **Shared.** Every attempt reuses the id from `Promptable.php:66`/`:130`. Each attempt re-runs the middleware and **re-dispatches `PromptingAgent`/`StreamingAgent` with the same id**, carrying a different `prompt->provider`/`model`. The failed attempt emits `StepFailed` and `AgentFailedOver`, never `AgentFailed`. | `Promptable.php:74-96, 273-288`; `GeneratesText.php:209-213`; probe §failover |
| Failover while streaming | **Shared**, but only while nothing has been yielded. Once a chunk has reached the consumer, the exception is rethrown (`Promptable.php:179-181`), `AgentFailed` fires (`StreamsText.php:104`, `retryable: ! hasYielded()`), and there is no failover. With a single configured provider there is no failover loop at all (`Promptable.php:134-146`). | `Promptable.php:151-192` |
| **(b) Each step** of a tool loop | **Shared.** Steps are told apart by `stepNumber` (0..n). Each tool call gets its own UUIDv7 `toolInvocationId` (`InvokesTools.php:26`). | `RunContext.php:20-26`; `TextGenerationLoop.php:106-115`; probe §tool loop |
| **(c) Agent called as a tool** | **New id** for the child, because `AgentTool::handle()` calls `$agent->prompt()` (`Tools/AgentTool.php:48`), which mints a fresh UUIDv7. The child's `AgentPrompt` carries `parentInvocationId` (the parent's id) and `parentToolInvocationId` (the `toolInvocationId` of the `InvokingTool` that wraps it). This holds for **any** agent prompted inside **any** tool handler, not only `AgentTool`, because `executeTool()` sets static `ParentInvocation` state around the handler (`InvokesTools.php:28-29`; `Gateway/ParentInvocation.php:29-40`; read at `Promptable.php:72, 132`). The child's events nest between the parent's `InvokingTool` and `ToolInvoked`. `AgentTool` swallows a child failure: the child emits `AgentFailed`, and the parent emits `ToolInvoked` (not `ToolFailed`) with the result `"Agent failed: …"` (`AgentTool.php:47-52`). | probe §tool loop |
| **(d) Streamed response** | One id, generated **eagerly** in `stream()` (`Promptable.php:130`) and readable on the returned object, but **every event is lazy**. Nothing is dispatched until the response is iterated (`StreamsText.php:76-79`; probe §stream before iteration). `AgentStreamed` fires only after full consumption (`StreamableAgentResponse.php:168-195`). A stream returned from a controller is iterated while Symfony sends the response (`StreamableAgentResponse.php:140-146`), that is, after the controller and the route middleware's `handle()` have returned. A consumer that `break`s out of `each()` early (`StreamableAgentResponse.php:57-66`) never triggers `AgentStreamed`. Each stream chunk carries the id through `withInvocationId()` (e.g. `TextGenerationLoop.php:213`). | |
| **(e) Queued** via `queue()` | **New id, minted in the worker.** `InvokeAgent::handle()` calls `$agent->prompt()` (`Jobs/InvokeAgent.php:30-35`), which runs `Promptable.php:66` there. `QueuedAgentResponse` exposes no id (`Responses/QueuedAgentResponse.php:10-22`). `ParentInvocation` is static and in-process, so a queued child never links to a parent invocation. What does cross the queue boundary is Laravel `Context`: it is dehydrated into the payload and hydrated on `JobProcessing` (`vendor/laravel/framework/src/Illuminate/Log/Context/ContextServiceProvider.php:43-55`). | |
| `broadcastOnQueue()` | `BroadcastAgent` mints its **own** UUIDv7 at dispatch (`Jobs/BroadcastAgent.php:39`) and stamps it on every broadcast chunk (`:57`). The agent run inside the job gets a different id from `Promptable.php:130`, so the broadcast id never matches the id on the events. | |

## 3. What a trace wants, and whether events reach it

| Data | Reachable? | Where |
|---|---|---|
| Final output text, total usage, responding provider/model | Yes | `AgentPrompted->response->text/usage/meta` (`Responses/TextResponse.php:39`; `Responses/Data/Meta.php:17-23`) |
| **Full message history sent to the model** | **Yes, per step**, without the system prompt | `StartingStep->messages`: conversation history (for `Conversational` agents) plus the new `UserMessage` plus prior assistant/tool-result messages (`GeneratesText.php:66-72`; `TextGenerationLoop.php:144-151`; doc at `Events/StartingStep.php:14`). Probe: 1 → 3 → 5 messages across 3 steps. |
| Messages produced by the run | Non-streamed: yes. **Streamed: no.** | `AgentResponse->messages` holds only the new messages (`TextGenerationLoop.php:103, 145, 150, 657`). `StreamedAgentResponse` never sets `messages` or `steps` (`Responses/StreamedAgentResponse.php:22-43`); the probe shows `steps=0 msgs=0`. |
| **System instructions** | **No event carries them** | They are resolved as `(string) $agent->instructions()` *after* `PromptingAgent` (`GeneratesText.php:79`, `StreamsText.php:86`) and passed straight to the gateway. The only route is to call `instructions()` again from the listener, which is what `src/LangfuseTracer.php:139` does. |
| **Tool definitions** (name, description, JSON schema) | **No event carries them** | They are resolved through `resolveTools($agent)` (`GeneratesText.php:81, 166-193`) and handed to the gateway. They can be recomputed from `$event->agent->tools()` (`HasTools`) plus `Tools/ToolNameResolver.php:9`, `Tool::description()`/`schema()` (`Contracts/Tool.php:15, 27`), but that re-invokes user code, and the `AgentTool`/`McpTool`/`ToolSearch` wrapping happens inside the provider. |
| Tool calls requested by the model (id, name, args) | Yes | `StepCompleted->response->toolCalls` (`Gateway/StepResponse.php:24-34`; `Responses/Data/ToolCall.php:10-18`), plus `finishReason` |
| Tool execution (args, result, duration, error) | Yes | `InvokingTool`/`ToolInvoked`/`ToolFailed`. **There is no `toolCall->id` on these events**: the provider's call id goes into `Tools\Request` (`InvokesTools.php:36`) but not into the event. Correlation goes through `toolInvocationId` plus order, or through the `ToolResult` (with `failed`/`denied`, `Responses/Data/ToolResult.php:10-18`) in the next `StartingStep->messages`. |
| Model parameters | Yes, per step | `StartingStep->options`: `maxSteps`, `maxTokens`, `temperature`, `topP`, `toolChoice`, cache attributes, and `providerOptions($provider)` (`Gateway/TextGenerationOptions.php:19-46`). The forced `toolChoice` is released after step 0 (`:51-70`). `PromptingAgent` lacks it, but `TextGenerationOptions::forAgent($agent)` is public static (`:75`). |
| Structured-output schema | No event | It is resolved after `PromptingAgent` (`GeneratesText.php:74`). The tracer recomputes it (`src/LangfuseTracer.php:140-142`). |
| Attachments | Yes | `PromptingAgent->prompt->attachments` (`Prompts/AgentPrompt.php:15, 46`), and inside `UserMessage::$attachments` in `StartingStep->messages` (`Messages/UserMessage.php:17-21`). These are `Files\*` objects (base64, local, remote, stored), so serializing them may mean reading the file. |
| **Per-step usage** | Yes, from `StepCompleted` only | `StepCompleted->response->usage` (`Usage`: prompt, completion, cache write, cache read, reasoning; `Responses/Data/Usage.php:10-16`), `->meta->model` (responding model), `->finishReason`, `->time`. Non-streamed responses also expose `->steps` (`Responses/Data/Step.php:17-24`). Streams do not; their usage arrives as one accumulated `StreamEnd` at the end of the loop (`TextGenerationLoop.php:284, 324-329`; gateways emit none, since `Gateway/` mentions `StreamEnd` only in `TextGenerationLoop.php`). |
| Step timing | Duration only | `StepCompleted/StepFailed->time` (ms, `hrtime`-based, `TextGenerationLoop.php:117, 137`). Events carry no start timestamp; the listener must take `now()` at `StartingStep`. |
| **Time to first token** | **No** | Stream chunks (`StreamStart`, `TextDelta`, …) are yielded through generators and are **never** dispatched as Laravel events (`TextGenerationLoop.php:258-264`). Their `timestamp` is `time()`, whole seconds (e.g. `Gateway/OpenAi/Concerns/HandlesTextGeneration.php:70`). `AgentStreamed->response->events` has every chunk, but only after the fact and with 1 s resolution. A TTFT measurement needs a hook on the consumer's iteration, outside the events. |
| Raw HTTP response | Per step | `StepCompleted->response->raw` (`Responses/Concerns/HasRawResponse.php:12`) |
| Errors | Yes | `StepFailed->exception` (provider), `ToolFailed->exception`, `AgentFailed->exception` (terminal), `AgentFailedOver->exception` (non-terminal). A stream error event survives on `StreamErrorException->error` (`Events/StepFailed.php:12`). |
| Nesting | Yes | `prompt->parentInvocationId`/`parentToolInvocationId` on `PromptingAgent` (see §2c) |
| Conversation id / user | Partial | `AgentResponse->conversationId/conversationUser` (`Responses/AgentResponse.php:15-17`) and on the approval events. Not on `PromptingAgent`. |

### Notable edges

- **A tool that throws aborts the run.** `ToolFailed` fires and the exception propagates out of the loop. `StepFailed` does **not** fire, because that step already completed (`TextGenerationLoop.php:137-139`). `AgentFailed` follows. If the tool's exception happens to implement `FailoverableException` and providers remain, the **whole agent fails over** and re-runs from step 0 under the same id. In approval resumptions, tool exceptions are caught and turned into a failed result (`TextGenerationLoop.php:526-531`), but `ToolFailed` still fires.
- **Middleware runs once per attempt**, and `PromptingAgent` carries the **post-middleware** prompt (`GeneratesText.php:56-62`). `AgentFailed` also prefers the processed prompt (`:216`).
- **Laravel does not match listeners on parent classes**, only on the exact class, interfaces and wildcards (`vendor/laravel/framework/src/Illuminate/Events/Dispatcher.php:406-456`). `StreamingAgent`/`AgentStreamed` therefore **do not** reach a listener registered for `PromptingAgent`/`AgentPrompted`.
- `ParentInvocation` is process-static state, set and restored in `finally` around synchronous tool execution (`ParentInvocation.php:14, 29-40`). That is safe for sequential Octane workers, but not for coroutine-concurrent runs in one process.

## 4. What is wrong in the current listener/tracer

Against `src/Listeners/TraceAgentPrompts.php` and `src/LangfuseTracer.php`:

1. **The failover premise is wrong.** `src/LangfuseTracer.php:27-29` says the fallback attempts "carry different `invocationId`s". In 0.11.2 they share one (§2a). Consequence: the second `PromptingAgent` overwrites `openGenerations[$invocationId]` (`src/LangfuseTracer.php:144`), so the failed first attempt **is never emitted**, and the `failed_over` flag set by `recordFailover()` (`:179-188`) lands on the discarded object. One generation per attempt needs a key of invocation + attempt, or a close of the pending generation on `AgentFailedOver`, which names the failed provider and model.
2. **Streaming is not traced at all.** The subscriber lists `PromptingAgent`/`AgentPrompted` (`src/Listeners/TraceAgentPrompts.php:33-34`), and Laravel won't route the subclasses `StreamingAgent`/`AgentStreamed` to them (§3 edges). Streamed `StepCompleted`/`AgentFailed` then hit no open generation and are silently dropped (`src/LangfuseTracer.php:171, 263`).
3. **Multi-step runs collapse into one generation.** `recordProviderTime()` overwrites `gen_ai.provider.duration_ms` on every step (`src/LangfuseTracer.php:175`), so only the last step's time survives. Per-step usage, model, finish reason and tool calls are discarded, and only the total usage from `AgentPrompted` is reported.
4. **Tool events are ignored.** No `InvokingTool`/`ToolInvoked`/`ToolFailed` handlers exist, so there are no tool spans, arguments, results or durations.
5. **Nested agents are flattened.** Every generation is parented to the root span (`src/LangfuseTracer.php:272`). The `parentInvocationId`/`parentToolInvocationId` on the prompt are never read, so a sub-agent appears as a sibling of its parent.
6. **The input is incomplete.** The generation input is `[system, user: prompt->prompt]` (`src/LangfuseTracer.php:151-154`). Conversation history and tool round-trips are missing (they live in `StartingStep->messages`), and so are attachments. On an approval continuation the user message is empty.
7. **`instructions()` runs twice per attempt.** It is called once by the tracer (`src/LangfuseTracer.php:139`) and once by laravel/ai (`GeneratesText.php:79`), and on failover this repeats per attempt. That costs a little if `instructions()` fetches a Langfuse prompt, and it risks a mismatch if `instructions()` is non-deterministic. The prompt-link side effect it relies on is deliberate.
8. **Approval events are ignored.** `ToolApprovalRequested`/`ToolApprovalResolved` are never handled. A paused run closes as a normal `AgentPrompted` with empty text and no marker.
9. **Queued agents are traced only by accident.** Context carries the trace and root span ids into the worker (§2e). The worker's `close()` then builds spans parented to the request's root, but the worker-scoped tracer has `rootStartedAt === null`, so `flush()` exports nothing (`src/LangfuseTracer.php:226-228`), and nothing calls `flush()` in a job anyway. Without a `startTrace()` (in request or job), `close()` drops every generation (`:263-265`), which means there is **no auto-tracing** without the wrapper today.

## Appendix: probe output

Fake gateway with providers `['openai', 'anthropic']`, where the openai attempt throws `RateLimitedException`. The parent agent has tools `[Child agent, Echo tool]` and fake responses `[ToolCall(Child), ToolCall(Echo), 'final answer']`. Ids are truncated to six characters.

```
## failover prompt()
PromptingAgent   inv=d8b5fc provider=openai
StartingStep     inv=d8b5fc step=0 provider=openai messages=1
StepFailed       inv=d8b5fc step=0 provider=openai
AgentFailedOver  inv=d8b5fc provider=openai
PromptingAgent   inv=d8b5fc provider=anthropic
StartingStep     inv=d8b5fc step=0 provider=anthropic messages=1
StepCompleted    inv=d8b5fc step=0 provider=anthropic
AgentPrompted    inv=d8b5fc provider=anthropic steps=1 msgs=1

## failover stream()
StreamingAgent   inv=2b59d6 provider=openai
StartingStep     inv=2b59d6 step=0 provider=openai messages=1
StepFailed       inv=2b59d6 step=0 provider=openai
AgentFailedOver  inv=2b59d6 provider=openai
StreamingAgent   inv=2b59d6 provider=anthropic
StartingStep     inv=2b59d6 step=0 provider=anthropic messages=1
StepCompleted    inv=2b59d6 step=0 provider=anthropic
AgentStreamed    inv=2b59d6 provider=anthropic steps=0 msgs=0

## tool loop prompt()  (response->invocationId = 518c8c)
PromptingAgent   inv=518c8c parent=- parentTool=-
StartingStep     inv=518c8c step=0 messages=1
StepCompleted    inv=518c8c step=0
InvokingTool     inv=518c8c tool=ddebef
PromptingAgent   inv=b63f63 parent=518c8c parentTool=ddebef
StartingStep     inv=b63f63 step=0 messages=1
StepCompleted    inv=b63f63 step=0
AgentPrompted    inv=b63f63 parent=518c8c parentTool=ddebef steps=1 msgs=1
ToolInvoked      inv=518c8c tool=ddebef
StartingStep     inv=518c8c step=1 messages=3
StepCompleted    inv=518c8c step=1
InvokingTool     inv=518c8c tool=c7e19a
ToolInvoked      inv=518c8c tool=c7e19a
StartingStep     inv=518c8c step=2 messages=5
StepCompleted    inv=518c8c step=2
AgentPrompted    inv=518c8c parent=- parentTool=- steps=3 msgs=5

## stream()
-- stream() returned, invocationId=12b565: no events yet
StreamingAgent   inv=12b565        (only once iterated)
StartingStep     inv=12b565 step=0 messages=1
StepCompleted    inv=12b565 step=0
AgentStreamed    inv=12b565 steps=0 msgs=0
```
