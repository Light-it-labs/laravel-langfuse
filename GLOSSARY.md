# Langfuse tracing for laravel/ai

Sends what `laravel/ai` does to Langfuse, so every Light-it product can inspect, debug and cost its LLM calls the way a Python team would with the official Langfuse SDK.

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

**Score**:
An evaluation attached to a trace, an observation, a session or a dataset run: user feedback, an evaluator's verdict or a correction, as a number, a boolean or a label. Scoring an observation judges that one step; scoring the trace judges the whole action.
_Avoid_: Rating, grade, evaluation (for the record itself); "feedback" is one source of scores, not their name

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
Whether content is sent to Langfuse at all; off unless a project opts in.
_Avoid_: Logging prompts

**Masking**:
Rewriting content before it leaves the application, so that captured content can still exclude what must not be sent.
_Avoid_: Redaction, scrubbing

**Pilot**:
A throwaway Laravel app wired to a local Langfuse, used to prove the package end to end before a real product adopts it.
_Avoid_: Sandbox, demo app
