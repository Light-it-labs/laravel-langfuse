# Local Langfuse

Langfuse OSS pinned to v4.88.0, the version production runs since 2026-11-27, for validating the package end to end. To check another version side by side, run a copy of `compose.yml` with the image tags changed, `name:` changed and `LANGFUSE_PORT`/`LANGFUSE_MINIO_PORT` moved, and point `LANGFUSE_E2E_HOST` at it.

```bash
docker compose -f docker/langfuse/compose.yml up -d
```

- UI: http://localhost:3000. The login and the project API keys are the `LANGFUSE_INIT_*` values in `compose.yml`.
- Set `LANGFUSE_PORT` or `LANGFUSE_MINIO_PORT` to move the host ports.
- `docker compose -f docker/langfuse/compose.yml down -v` wipes every trace.

v4 runs in `events_only` mode, so the legacy read endpoints (`/api/public/traces`, `/api/public/observations`) answer with an error. Read back through `/api/public/v2/observations` (pass `fields=`, e.g. `core,basic,io,metadata,model,usage,time`), or use the UI. On 4.59.0 that endpoint returns strings containing a backslash (a PHP class name, say) unescaped, which is invalid JSON; parse leniently.

Only send synthetic prompts here, never real patient data.
