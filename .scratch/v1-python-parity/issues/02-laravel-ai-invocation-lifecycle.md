# laravel/ai invocation lifecycle

Type: research
Status: resolved
Blocked by:

## Question

What does `laravel/ai` 0.11.x (as resolved in `vendor/`) dispatch, and when, across the life of an agent call? List every event and what it carries: prompting, prompted, failed, steps, failover, streaming, and tool invocation. Map how `invocationId` behaves across a failover, a multi-step tool loop, an agent invoked as another agent's tool, a streamed response and a queued agent (`->queue()`). Also say which data a trace would want and is reachable from the events: full message history, tool definitions and calls, model parameters, attachments, per-step usage, and time to first token.

## Answer

Checked against laravel/ai v0.11.2 in `vendor/`. A run emits `PromptingAgent` (`StreamingAgent` for streams), then `StartingStep`/`StepCompleted`/`StepFailed` once per step and `InvokingTool`/`ToolInvoked`/`ToolFailed` once per tool call, and ends with `AgentPrompted` (`AgentStreamed`) or `AgentFailed`. `AgentFailedOver` fires between failover attempts, and `ToolApprovalRequested`/`ToolApprovalResolved` fire when a run pauses or resumes for approval.

`invocationId` is a UUIDv7 minted once per `prompt()`/`stream()` call. Every failover attempt shares it, and each attempt re-fires `PromptingAgent`. Every step of a tool loop also shares it; steps are told apart by `stepNumber`, and each tool call gets its own `toolInvocationId`. A sub-agent called as a tool gets a **new** id, and its `AgentPrompt` records `parentInvocationId`/`parentToolInvocationId`. A stream mints its id eagerly but dispatches every event lazily while it is consumed. A queued agent mints its id in the worker and has no parent link.

Per-step message history, model parameters, attachments, per-step usage, tool calls and tool results are all reachable from events. Three things are not: the system instructions, the tool definitions and time to first token. Streamed responses also lack `steps`/`messages`.

The current listener is wrong on several counts. It assumes failover attempts carry different ids, so the failed attempt's generation is silently lost. It does not trace streams, because Laravel doesn't route subclass events to parent-class listeners. It also collapses steps into one generation, ignores tool, approval and nesting data, and flattens sub-agents.

Full findings with file/line citations: [../research/laravel-ai-invocation-lifecycle.md](../research/laravel-ai-invocation-lifecycle.md)
