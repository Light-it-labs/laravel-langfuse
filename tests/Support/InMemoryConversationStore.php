<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;

/**
 * Remembers conversations without a database, handing out predictable ids.
 */
final class InMemoryConversationStore implements ConversationStore
{
    /** @var array<string, list<string>> */
    public array $conversations = [];

    public function latestConversationId(string $participantType, string|int $participantId): string|null
    {
        return array_key_last($this->conversations);
    }

    public function storeConversation(string|null $participantType, string|int|null $participantId, string $title): string
    {
        $id = 'conversation-' . (count($this->conversations) + 1);
        $this->conversations[$id] = [];

        return $id;
    }

    public function storeUserMessage(string $conversationId, string|null $participantType, string|int|null $participantId, AgentPrompt $prompt): string
    {
        $this->conversations[$conversationId][] = $prompt->prompt;

        return 'message-' . count($this->conversations[$conversationId]);
    }

    public function storeAssistantMessage(string $conversationId, string|null $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response): string|null
    {
        $this->conversations[$conversationId][] = $response->text;

        return 'message-' . count($this->conversations[$conversationId]);
    }

    public function getLatestConversationMessages(string $conversationId, int $limit): Collection
    {
        return new Collection();
    }

    public function storeApprovalResults(string $conversationId, string|null $participantType, string|int|null $participantId, array $toolResults): void
    {
    }
}
