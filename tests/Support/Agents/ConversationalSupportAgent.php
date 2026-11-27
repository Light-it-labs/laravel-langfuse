<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

final class ConversationalSupportAgent implements Agent, Conversational, HasTools
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): string
    {
        return 'You are a support agent who remembers the conversation.';
    }

    public function tools(): iterable
    {
        return [new LookupOrder(), new SupportAgent()];
    }
}
