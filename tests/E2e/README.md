# E2e suite

Opt-in checks against the local Langfuse in `docker/langfuse` (4.59.0). The default `pest` run skips this suite.

- `composer test:e2e` replays each scenario in `scenarios.json` through the real tracer and HTTP export. It then checks that `LangfuseFake` decodes every observation exactly as `/api/public/v2/observations` reads it back (ticket 12, F6), and every score as `/api/public/v3/scores` reads it back. `ScoresTest.php` ports the Python SDK's score e2e cases.
- `composer parity` replays the same scenarios through the Python SDK (`langfuse==5.0.2`, in a throwaway `uv` environment) and through this package, and diffs both read-backs, scores included, after normalising ids, timestamps, `scope.*`, `resourceAttributes.*` and `attributes.*` (ticket 14). Costs are compared with a tolerance. Accepted divergences live in `python/known_differences.json`; any other difference fails the run.

Both read the host and keys from `LANGFUSE_E2E_HOST`, `LANGFUSE_E2E_PUBLIC_KEY` and `LANGFUSE_E2E_SECRET_KEY`, defaulting to the compose file's values. Scenarios use synthetic data only.
