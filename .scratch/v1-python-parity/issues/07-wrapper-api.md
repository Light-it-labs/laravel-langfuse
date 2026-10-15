# Wrapper API

Type: grilling
Status: open
Blocked by: 01, 05

## Question

What is the PHP surface that stands in for the Python SDK's `@observe`, `start_as_current_observation` and `propagate_attributes` (v5 dropped `update_current_trace`; trace input and output come from the root observation)? Decide the facade and method names, closure-based versus begin/end, return values, behaviour when the closure throws, how non-LLM steps (retrieval, own tools) become observations, and how user_id, session_id, tags, metadata, version and release get set. Also decide whether anything is inferred by default (for example the authenticated user) or always explicit.

Also decide, from [Trace unit and nesting](05-trace-unit-and-nesting.md): whether the wrapper offers a way to stop a queued agent from joining the dispatching trace, and whether `session_id` defaults to laravel/ai's `conversationId` for conversational agents.
