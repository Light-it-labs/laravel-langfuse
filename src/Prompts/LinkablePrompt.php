<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

/**
 * A Langfuse prompt a generation can be linked to, as the Python SDK links a prompt object passed
 * as `prompt=`. A fallback prompt (one compiled into the build because Langfuse couldn't answer)
 * is never linked: there is no Langfuse version to point at.
 */
interface LinkablePrompt
{
    public function name(): string;

    public function version(): int;

    public function isFallback(): bool;
}
