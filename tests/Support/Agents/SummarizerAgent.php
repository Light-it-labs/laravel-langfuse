<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

final class SummarizerAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Summarize in one line.';
    }
}
