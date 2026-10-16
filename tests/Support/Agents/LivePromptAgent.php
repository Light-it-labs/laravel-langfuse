<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Lightit\Langfuse\Facades\Langfuse;

/**
 * Serves its instructions from a managed text prompt, compiled, the way an app would.
 */
final class LivePromptAgent implements Agent
{
    use Promptable;

    public static string $promptName = 'support/system';

    public function instructions(): string
    {
        return Langfuse::getPrompt(self::$promptName, fallback: 'You support {{product}}.')->compile(product: 'Acme');
    }
}
