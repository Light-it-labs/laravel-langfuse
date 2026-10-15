# Export and runtime lifecycle

Type: grilling
Status: open
Blocked by: 01, 05

## Question

How and when do traces leave the application? Decide queued job versus after-response versus synchronous export, and the behaviour on the `sync` queue connection and when no worker runs. Decide how state is isolated per HTTP request, per queue job and per Octane request (including concurrent ones), and how long-running jobs with many agent calls are handled. Decide where sampling and `tracing_enabled` are evaluated, and what `flush()` means. Keep parity with the Python SDK's batching semantics where Laravel allows it.
