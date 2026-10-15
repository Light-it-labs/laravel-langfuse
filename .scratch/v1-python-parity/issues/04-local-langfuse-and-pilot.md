# Local Langfuse and pilot app

Type: task
Status: resolved
Blocked by:

## Question

Stand up what every validation ticket needs. First, a Docker Compose file in the package (`docker/langfuse/`) that runs Langfuse OSS pinned to v4.59.0, matching production, with a project and API keys. Second, a throwaway Laravel 13 app outside the repo, with `laravel/ai` and this package installed through a Composer `path` repository, able to call OpenAI, Anthropic and Gemini. The agent does the setup. The human puts provider API keys into the pilot's local `.env`; keys never enter the repo or the conversation. The pilot uses synthetic prompts only. Record the URLs, where the keys live, and how to run it.

## Answer

Done. Both pieces are up and an export already lands end to end.

- **Local Langfuse:** [docker/langfuse/compose.yml](../../../docker/langfuse/compose.yml), with run notes in [its README](../../../docker/langfuse/README.md). It runs `langfuse` and `langfuse-worker` pinned to **4.59.0** (health reports `"version":"4.59.0"`). The UI is at http://localhost:3000, and only the web and MinIO ports are published, on 127.0.0.1. A headless bootstrap creates the org `lightit-local`, the project `pilot`, an API key pair and a login, all of them the `LANGFUSE_INIT_*` values in the compose file.
- **Pilot app:** `~/Documents/GitHub/laravel-langfuse-pilot`, a sibling of this repo with its own local git repo and no remote. It runs Laravel 13.36.0 with `laravel/ai` 0.11.2, and this package is symlinked through a Composer `path` repository, so edits here show up there immediately. `App\Ai\Agents\PilotAgent` plus `php artisan pilot:prompt {openai|anthropic|gemini} [--model=] [--prompt=]` send one prompt wrapped in `startTrace()`/`flush()`. In the pilot's `.env`, `QUEUE_CONNECTION=sync` makes the export run inline, `LANGFUSE_*` points at the local instance, and `LANGFUSE_CAPTURE_CONTENT=true` is safe because prompts are synthetic.
- **Provider keys (human step):** fill in `OPENAI_API_KEY`, `ANTHROPIC_API_KEY` and `GEMINI_API_KEY` in the pilot's `.env`, which Laravel gitignores. Keys never go in this repo or the conversation.

Facts later tickets depend on:
- With no provider key, `pilot:prompt openai` already produced a trace in local v4.59.0: a root span and a child `GENERATION` with `level: ERROR` carrying the provider's 401 message, `environment: local`, correct parent/child ids and timestamps. The OTLP export path works on self-hosted as-is.
- Self-hosted v4.59.0 runs in **`events_only` mode**: `/api/public/traces` and `/api/public/observations` reject reads. Reading back goes through **`/api/public/v2/observations`**, which matters for [Current export on self-hosted v4.59](13-current-export-on-self-hosted.md) and any test that checks what landed.
