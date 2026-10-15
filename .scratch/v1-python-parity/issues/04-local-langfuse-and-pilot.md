# Local Langfuse and pilot app

Type: task
Status: open
Blocked by:

## Question

Stand up what every validation ticket needs. First, a Docker Compose file in the package (`docker/langfuse/`) that runs Langfuse OSS pinned to v4.59.0, matching production, with a project and API keys. Second, a throwaway Laravel 13 app outside the repo, with `laravel/ai` and this package installed through a Composer `path` repository, able to call OpenAI, Anthropic and Gemini. The agent does the setup. The human puts provider API keys into the pilot's local `.env`; keys never enter the repo or the conversation. The pilot uses synthetic prompts only. Record the URLs, where the keys live, and how to run it.
