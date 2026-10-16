# Masking contract

Type: grilling
Status: resolved
Blocked by: 01

## Question

What is the masking hook's contract, mirroring the Python SDK's `mask`? Decide what it receives (input, output, metadata, schemas), its signature and how it is registered, how it relates to content capture (only runs when capture is on? also on metadata when off?), and what happens when the mask itself throws. A failing mask must never leak unmasked content.

## Answer

Python v5's legacy `mask`, unchanged in behaviour ([Python SDK tracing surface](01-python-sdk-tracing-surface.md) §5).

**Registration**
- Config `langfuse.mask`: a class name that the container resolves and invokes. This survives `config:cache`.
- Or `Langfuse::mask(Closure $mask)` in a service provider.
- The last one registered wins.

**Signature.** `fn (mixed $data): mixed`. It receives one field's decoded value and returns the value to send, which must be JSON-encodable.

**What it applies to**
- The `input`, `output` and `metadata` of every observation the package writes: auto-traced agents, generations and tools, plus the wrapper.
- It runs on creation and on every `update`, once per non-null field, synchronously.

**What it doesn't touch**
- Propagated attributes (user, session, tags, trace metadata, trace name), observation names, model, model parameters, usage, status messages.
- Observations of sampled-out traces, or when tracing is disabled. It isn't called at all.

**Content capture**
- When capture is off, input and output are never recorded, so the mask never sees them.
- Metadata is always recorded and always masked.

**Failure fails closed**
- If the mask throws, or returns something that can't be JSON-encoded, the field becomes `"<fully masked due to failed mask function>"`. For metadata, each key's value is replaced instead.
- The error is logged with the exception class only, never the data.
- The application call is never interrupted.

**Not in v1:** Python's export-stage `mask_otel_spans`. It is a second, optional hook and stays a follow-up if compliance asks for an export-time last line of defence.
