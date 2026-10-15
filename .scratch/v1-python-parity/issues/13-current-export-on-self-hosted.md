# Current export on self-hosted v4.59

Type: task
Status: open
Blocked by: 04

## Question

Does the package as it stands today land correctly in self-hosted Langfuse v4.59.0? Run the pilot against all three providers with an explicit `startTrace()`/`flush()` and check the result in Langfuse: traces and generations appear and nest, ids, timestamps and attributes are read correctly, usage and cost show up, prompt management fetches and links a prompt, and the `x-langfuse-ingestion-version: 4` header is honoured. Record every difference from Langfuse Cloud. These facts feed the trace shape, usage and lifecycle decisions.
