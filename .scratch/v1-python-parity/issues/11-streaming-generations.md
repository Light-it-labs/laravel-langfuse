# Streaming generations

Type: grilling
Status: resolved
Blocked by: 02, 05

## Question

How does a streamed agent response become a generation? Decide when the generation opens and closes, how output is assembled, whether time to first token (`completion_start_time`) is recorded, where usage comes from at the end of the stream, and what a stream abandoned by the client looks like.

## Answer

Python's streaming rule is that the generation ends when the stream is exhausted or closed and `completion_start_time` is taken on the first chunk. Here it is mapped onto `laravel/ai`'s lazy stream events ([laravel/ai invocation lifecycle](02-laravel-ai-invocation-lifecycle.md) §2d and §3).

**S1. Same shape as `prompt()`.** The listener also subscribes to `StreamingAgent` and `AgentStreamed`, because Laravel won't route subclasses to the parent's listener. A stream then yields exactly the trace a `prompt()` would: an `agent` observation, plus one `generation` per step from `StartingStep`/`StepCompleted` and one tool per tool call.

**S2. Open and close.**
- The agent observation opens at `StreamingAgent`, the first iteration. It closes at `AgentStreamed` (full consumption) or `AgentFailed`.
- Each generation opens at `StartingStep` and closes at `StepCompleted` or `StepFailed`.

**S3. Output and usage.**
- `StepCompleted` carries the step's full `StepResponse` in streams too (text, tool calls, usage, `meta->model`), so output and usage are per step, exactly as for `prompt()`.
- The agent's output is the final text from `AgentStreamed->response`.

**S4. Time to first token: not recorded in v1.** No event fires per chunk, and chunk timestamps have one-second resolution, so `completion_start_time` stays unset. Follow-up: propose upstream to `laravel/ai` a first-chunk event or timestamp, then set it.

**S5. Abandoned stream.** A consumer that stops early, or a client that disconnects, never triggers `AgentStreamed` (and maybe not `StepCompleted`). The [lifecycle](10-export-and-runtime-lifecycle.md) safety net ends whatever is open at the end of the request, at WARNING with `"Not ended before the request finished"`. Usage is absent for the unfinished step.

**S6. Streams returned from a wrapper.** A stream returned from a controller is iterated after the controller and its middleware have returned, so the wrapper's observation would already be closed when `StreamingAgent` fires.
- **Rule:** when an `observe` closure returns a `StreamableAgentResponse`, the tracer records `invocationId → (current observation, propagated attributes)`. The id is readable eagerly.
- It then defers the wrapper's end to the stream's `then()` callback, which is Python's generator wrapping.
- When `StreamingAgent` fires later with that id, the agent nests under the wrapper.
- A stream created inside a wrapper but neither returned nor iterated before it closed becomes its own trace (documented).

**S7. Failover while streaming.** Failover before any chunk reaches the consumer behaves like `prompt()`: one generation per attempt, with the failed one at ERROR. After the first chunk, `laravel/ai` rethrows, and the agent observation ends at ERROR.
