<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

/**
 * The prompts Langfuse failed to serve in this unit of work. laravel/ai and the agent tracing both
 * call an Agent's instructions(), so with a cold cache during an outage each call would wait out
 * the fetch and its retries again; the second one fails fast instead. Scoped, so the next request
 * or job asks Langfuse afresh. The Python SDK has no such memo because it calls the prompt once.
 *
 * @internal
 */
final class FailedPromptFetches
{
    /** @var array<string, array{name: string, error: PromptRequestFailed}> */
    private array $failures = [];

    public function record(string $key, string $name, PromptRequestFailed $error): void
    {
        $this->failures[$key] = ['name' => $name, 'error' => $error];
    }

    public function find(string $key): PromptRequestFailed|null
    {
        return $this->failures[$key]['error'] ?? null;
    }

    public function forget(string|null $name = null): void
    {
        $this->failures = $name === null
            ? []
            : array_filter($this->failures, static fn (array $failure): bool => $failure['name'] !== $name);
    }
}
