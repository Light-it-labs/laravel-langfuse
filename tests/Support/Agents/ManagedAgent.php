<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Lightit\Langfuse\LangfusePrompts;

final class ManagedAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return app(LangfusePrompts::class)->resolve('support-instructions', 'The compiled instructions.');
    }
}
