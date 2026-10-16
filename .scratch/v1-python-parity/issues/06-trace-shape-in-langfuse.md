# Trace shape in Langfuse

Type: prototype
Status: resolved
Blocked by: 02, 04, 05

## Question

What should a `laravel/ai` trace look like in the Langfuse UI? Decide the observation hierarchy and types (agent, generation per step, tool, span), what each observation carries (input messages, tool definitions and calls, model parameters, usage, cost, prompt link, metadata, errors), and how a failover or failed step reads. Render a prototype trace into the local Langfuse and react to it there.

## Answer

Variant A of the prototype, as rendered into the local Langfuse 4.59.0. Q1–Q5 were taken as recommended; the user can still overturn any of them. The prototype (`prototypes/trace-shape/send.php`, which sends variants A–D) lives on the local branch `prototype/trace-shape`, out of `main`.

**Hierarchy.** One `agent` observation per `invocationId`. Under it, in time order:
- one `generation` per step per failover attempt;
- one `tool` per tool call, as a sibling of the generation that requested it.

A sub-agent is an `agent` nested under its `tool` observation, never under the generation. With no open trace, the root is the agent observation. Inside an open observation, the agent observation nests under it (variant D).

**Agent observation**
- Name: the agent's short class name (`SupportAgent`). With no open trace, the trace name is the same.
- Input: the user prompt. Output: the final text.
- Metadata:
  - `agent` (FQCN) and `invocation_id`;
  - `tools`: each tool's name and description, computed once and guarded so it never throws;
  - `attachments`: type, name, MIME type and size only, never bytes;
  - `awaiting_approval` with the pending tool names when the run pauses.
- Trace input and output mirror the root observation (Python v5), so no separate trace input/output is sent.

**Generation**
- Name: the agent's short class name. Metadata carries `step` (0-based), `provider`, `finish_reason` and `invocation_id`.
- Input: the messages sent for that step, from `StartingStep->messages`, with the system instructions prepended as `{role: system}`. The instructions are resolved once per attempt, which is also where the prompt link is read.
- Output: the step's text and tool calls.
- Model: the responding model (`meta->model`). Model parameters come from `StartingStep->options`.
- Usage: the step's own usage, mapped by [Usage details mapping](09-usage-details-mapping.md).
- Prompt link: `langfuse.observation.prompt.name` and `langfuse.observation.prompt.version` when `LangfusePrompts` resolved one.
- Timing: starts at `StartingStep` and ends at `StepCompleted` or `StepFailed`.

**Tool**
- Name: the tool's name.
- Input: its arguments. Output: its result.
- `ToolFailed` → level ERROR with the exception message.

**Failover**
- Attempts stay flat siblings under the agent, with no chain per attempt (variant C was rejected as noise).
- The failed attempt's generation gets level ERROR, the exception as status message, and metadata `failed_over=true`.

**Errors.** The level is ERROR and the status message is the exception message. Agent-level failure (`AgentFailed`) marks the agent observation as ERROR as well.

**Observed in the pilot on 4.59.0:** the server moves the agent observation's `metadata.tools` into its input, shown as `{prompt, tools}` (just `{tools}` with capture off), which is how the UI renders tool definitions. No change needed.

**Content capture off.** Every input, output and message drops out. The hierarchy, names, models, parameters, usage, cost, timings, levels and status messages stay.

Verified in the UI: the hierarchy renders, the AGENT, GENERATION and TOOL types render, cost is computed per generation including `input_cache_read`, and propagated `user.id`, `session.id`, metadata and version show on the trace.

**Superseded in part (2026-10-16):** see [the consolidated parity decisions](../research/parity-consolidated.md#decisions-taken-by-the-user-2026-10-16): generation input, name and usage keys now follow the Python SDK exactly.
