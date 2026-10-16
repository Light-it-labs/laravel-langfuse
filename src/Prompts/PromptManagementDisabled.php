<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use RuntimeException;

/**
 * `langfuse.prompts.enabled` is off, so a prompt with no fallback cannot be served.
 */
final class PromptManagementDisabled extends RuntimeException
{
}
