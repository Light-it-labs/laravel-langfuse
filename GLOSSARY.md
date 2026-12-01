# Langfuse tracing for laravel/ai

Sends what `laravel/ai` does to Langfuse, so a Laravel app can inspect, debug and cost its LLM calls the way a Python app would with the official Langfuse SDK.

## Language

### Langfuse

**Trace**:
The record of one user-facing action, holding every observation that served it.
_Avoid_: Log, run, request

**Observation**:
One timed step inside a trace; observations nest to show which step caused which.
_Avoid_: Span (except when talking about OTLP on the wire), event

**Generation**:
An observation that is a single call to a model, carrying the model, its usage and its cost.
_Avoid_: Completion, LLM call

**Usage details**:
The token counts of a generation, split by kind (input, cached input, output, reasoning), from which Langfuse derives cost.
_Avoid_: Tokens, usage

### This package

**Auto-tracing**:
Tracing that happens with no application code: installing the package and setting its environment is enough.
_Avoid_: Automatic instrumentation, magic

**Content**:
The prompts, completions and schemas that pass through a generation, as opposed to its timings, usage and errors.
_Avoid_: Payload, data

**Content capture**:
Whether content is sent to Langfuse at all; on by default, as in the Python SDK, and switched off where content must stay in the app.
_Avoid_: Logging prompts

**Masking**:
Rewriting content before it leaves the application, so that captured content can still exclude what must not be sent.
_Avoid_: Redaction, scrubbing

**Local Langfuse**:
The Langfuse in `docker/langfuse`, which the e2e suite and the Python parity check run against.
_Avoid_: Sandbox, pilot
