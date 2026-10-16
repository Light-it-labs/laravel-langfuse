<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

#[Temperature(0.2)]
#[MaxTokens(1024)]
final class SupportAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a support agent for an online store.';
    }

    public function tools(): iterable
    {
        return [new LookupOrder(), new SummarizerAgent(), new BrokenTool()];
    }
}
