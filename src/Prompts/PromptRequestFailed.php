<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use RuntimeException;
use Throwable;

/**
 * Langfuse couldn't serve or store a prompt: it was unreachable, answered with an error status, or
 * returned something that isn't a prompt.
 */
class PromptRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly int|null $status = null, Throwable|null $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
