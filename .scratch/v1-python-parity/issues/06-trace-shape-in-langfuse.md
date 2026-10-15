# Trace shape in Langfuse

Type: prototype
Status: open
Blocked by: 02, 04, 05

## Question

What should a `laravel/ai` trace look like in the Langfuse UI? Decide the observation hierarchy and types (agent, generation per step, tool, span), what each observation carries (input messages, tool definitions and calls, model parameters, usage, cost, prompt link, metadata, errors), and how a failover or failed step reads. Render a prototype trace into the local Langfuse and react to it there.
