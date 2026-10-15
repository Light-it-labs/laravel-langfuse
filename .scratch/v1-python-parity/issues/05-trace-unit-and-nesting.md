# Trace unit and nesting

Type: grilling
Status: resolved
Blocked by: 01, 02

## Question

What is one trace when nobody calls the wrapper? Decide what opens a trace automatically and what joins an already open one: failover attempts, steps of a tool loop, an agent called as another agent's tool, a queued agent continuing work from a request, and several independent agent calls in one HTTP request or job. Also decide when an automatically opened trace ends and gets flushed. The answer must match how the Python SDK behaves with no active span versus inside one.

## Answer

Resolved by the Python SDK v5 parity rule (Q1–Q5) plus two Laravel-specific decisions from the user (Q6–Q7). Facts from [Python SDK tracing surface](01-python-sdk-tracing-surface.md) and [laravel/ai invocation lifecycle](02-laravel-ai-invocation-lifecycle.md).

1. **No open trace → one trace per top-level call.** Each `prompt()`/`stream()` with no active trace opens its own trace and ends it on `AgentPrompted`, `AgentStreamed` or `AgentFailed` for that `invocationId`. Every tool-loop step, tool call and failover attempt sharing the `invocationId` belongs to it.
2. **Open trace → join it.** Inside the wrapper, or any open observation, a call nests as a child of the active observation instead of opening a trace.
3. **No implicit grouping.** Independent calls in one HTTP request or job are separate traces. Grouping is the wrapper's job, or `session_id`'s.
4. **Nested agents nest under their tool.** An agent prompted inside a tool handler (it carries `parentInvocationId`/`parentToolInvocationId`) becomes a child of that tool's observation, in the parent's trace.
5. **Failover stays in one trace.** Each attempt is its own generation. A failed attempt is kept at ERROR level, naming the provider and model that failed.
6. **Queued agents join the dispatching trace.** Laravel `Context` carries the open trace into the worker, and the queued run nests under the observation that was active at dispatch. With no open trace at dispatch, the worker run opens its own. Whether the wrapper offers a way to cut that link goes to [Wrapper API](07-wrapper-api.md).
7. **Tool approvals split traces.** A run that pauses for approval ends its trace, marked as awaiting approval. The resumption is a new trace, correlated through `session_id`. Whether `session_id` defaults to laravel/ai's `conversationId` goes to [Wrapper API](07-wrapper-api.md).

Handed elsewhere: observation names and types go to [Trace shape in Langfuse](06-trace-shape-in-langfuse.md). A safety-net flush for traces that never close (abandoned streams, crashes) goes to [Export and runtime lifecycle](10-export-and-runtime-lifecycle.md) and [Streaming generations](11-streaming-generations.md), and so does in-process coroutine concurrency, since `ParentInvocation` is process-static.
