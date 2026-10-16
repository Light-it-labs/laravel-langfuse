<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

/**
 * Langfuse has no prompt by that name, version or label: the Python SDK's `NotFoundError`, which
 * also evicts the cached copy.
 */
final class PromptNotFound extends PromptRequestFailed
{
}
