<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Files\File;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\ToolNameResolver;
use Throwable;

/**
 * @internal Turns laravel/ai's agent objects into what a Langfuse observation carries: messages in
 * the chat shape Langfuse renders, and descriptions of tools and files that never include bytes.
 */
final class AgentPayload
{
    /**
     * The messages sent for a step, with the system instructions first, as the provider sees them.
     *
     * @param array<array-key, mixed> $messages
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(string|null $instructions, array $messages): array
    {
        $rendered = $instructions === null || $instructions === ''
            ? []
            : [['role' => 'system', 'content' => $instructions]];

        foreach ($messages as $message) {
            if (! $message instanceof Message) {
                continue;
            }

            array_push($rendered, ...self::message($message));
        }

        return $rendered;
    }

    /**
     * A step's text; the assistant turn with its tool calls and reasoning when it has any; or, for
     * the OpenAI Responses API, its output items as the Python SDK records them.
     *
     * @return string|array<array-key, mixed>
     */
    public static function stepOutput(StepResponse $response): string|array
    {
        $responsesOutput = self::responsesOutput($response);

        if ($responsesOutput !== null) {
            return count($responsesOutput) === 1 ? $responsesOutput[0] : $responsesOutput;
        }

        $reasoned = $response->reasoning !== '' || ($response->usage->reasoningTokens ?? 0) > 0;

        if ($response->toolCalls === [] && ! $reasoned) {
            return $response->text;
        }

        // A reasoning block whenever the model reasoned, as the Python SDK records the Responses
        // API's reasoning item: the text (an OpenAI summary, Anthropic's thinking, Gemini's
        // thoughts) when the provider returned it, empty when it only reported the tokens.
        return array_filter([
            'role' => 'assistant',
            'reasoning' => $reasoned ? $response->reasoning : null,
            'content' => $response->text,
            'tool_calls' => $response->toolCalls === [] ? null : array_map(self::toolCall(...), $response->toolCalls),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The Python SDK records an OpenAI Responses API call's `output` items as they came back: the
     * `reasoning` item (with its summary when one was requested) and the `message` item. Only the
     * encrypted reasoning laravel/ai asks for to carry state between steps is left out, as an
     * opaque blob. Null for other providers and for streams, which keep no raw response.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private static function responsesOutput(StepResponse $response): array|null
    {
        try {
            $data = $response->raw?->json();
        } catch (Throwable) {
            return null;
        }

        if (! is_array($data) || ($data['object'] ?? null) !== 'response' || ! is_array($data['output'] ?? null) || $data['output'] === []) {
            return null;
        }

        $items = [];

        foreach ($data['output'] as $item) {
            if (is_array($item)) {
                $items[] = array_diff_key($item, ['encrypted_content' => true]);
            }
        }

        return $items === [] ? null : $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function modelParameters(TextGenerationOptions|null $options, string $provider): array|null
    {
        if ($options === null) {
            return null;
        }

        try {
            $providerOptions = $options->providerOptions($provider);
        } catch (Throwable) {
            $providerOptions = null;
        }

        $parameters = array_filter([
            'max_tokens' => $options->maxTokens,
            'temperature' => $options->temperature,
            'top_p' => $options->topP,
            'max_steps' => $options->maxSteps,
            'tool_choice' => $options->toolChoice === null
                ? null
                : ($options->toolChoice->toolName ?? $options->toolChoice->mode),
            ...self::flattenReasoningOptions($providerOptions ?? []),
        ], static fn (mixed $value): bool => $value !== null);

        return $parameters === [] ? null : $parameters;
    }

    /**
     * The Python SDK flattens the Responses API's nested `reasoning` and `text` options into
     * `reasoning_effort`, `reasoning_summary` and `verbosity` model parameters.
     *
     * @param array<array-key, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function flattenReasoningOptions(array $options): array
    {
        $options = array_filter($options, is_string(...), ARRAY_FILTER_USE_KEY);
        $reasoning = is_array($options['reasoning'] ?? null) ? $options['reasoning'] : null;
        $text = is_array($options['text'] ?? null) ? $options['text'] : null;

        if ($reasoning !== null) {
            unset($options['reasoning']);
            $options['reasoning_effort'] = $reasoning['effort'] ?? null;
            $options['reasoning_summary'] = $reasoning['summary'] ?? null;
        }

        if ($text !== null && array_key_exists('verbosity', $text)) {
            unset($options['text']);
            $options['verbosity'] = $text['verbosity'];
        }

        return $options;
    }

    /**
     * Each tool the agent offers, by name and description. Resolving tools runs app code, so any
     * failure leaves the list out rather than the trace.
     *
     * @return list<array{name: string, description: string}>
     */
    public static function tools(Agent $agent): array
    {
        if (! $agent instanceof HasTools) {
            return [];
        }

        try {
            $tools = [];

            foreach ($agent->tools() as $tool) {
                $tool = $tool instanceof Agent ? new AgentTool($tool) : $tool;

                $tools[] = match (true) {
                    $tool instanceof Tool => [
                        'name' => self::toolName($tool),
                        'description' => (string) $tool->description(),
                    ],
                    default => ['name' => class_basename($tool), 'description' => ''],
                };
            }

            return $tools;
        } catch (Throwable) {
            return [];
        }
    }

    public static function toolName(Tool $tool): string
    {
        try {
            return ToolNameResolver::resolve($tool);
        } catch (Throwable) {
            return class_basename($tool);
        }
    }

    /**
     * Describes files without reading them: remote and stored files have no size here, because
     * finding it would mean fetching them.
     *
     * @param iterable<mixed> $attachments
     *
     * @return list<array{type: string, name: string|null, mime: string|null, size: int|null}>
     */
    public static function attachments(iterable $attachments): array
    {
        $described = [];

        foreach ($attachments as $attachment) {
            if (! $attachment instanceof File) {
                continue;
            }

            $described[] = [
                'type' => Str::kebab(class_basename($attachment)),
                'name' => self::guarded(static fn (): string|null => $attachment->name()),
                'mime' => self::guarded(static fn (): string|null => $attachment->mimeType()),
                'size' => self::guarded(static fn (): int|null => self::size($attachment)),
            ];
        }

        return $described;
    }

    /**
     * @param iterable<mixed> $pendingApprovals
     *
     * @return list<string>
     */
    public static function pendingToolNames(iterable $pendingApprovals): array
    {
        $names = [];

        foreach ($pendingApprovals as $approval) {
            if ($approval instanceof PendingApproval) {
                $names[] = $approval->tool;
            }
        }

        return $names;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function message(Message $message): array
    {
        return array_values(match (true) {
            $message instanceof UserMessage => [array_filter([
                'role' => 'user',
                'content' => $message->content,
                'attachments' => self::attachments($message->attachments) ?: null,
            ], static fn (mixed $value): bool => $value !== null)],
            $message instanceof AssistantMessage => [array_filter([
                'role' => 'assistant',
                'content' => $message->content,
                'tool_calls' => $message->toolCalls
                    ->map(self::toolCall(...))
                    ->values()
                    ->all() ?: null,
            ], static fn (mixed $value): bool => $value !== null)],
            $message instanceof ToolResultMessage => $message->toolResults
                ->map(static fn (ToolResult $result): array => [
                    'role' => 'tool',
                    'tool_call_id' => $result->id,
                    'name' => $result->name,
                    'content' => $result->result,
                ])
                ->values()
                ->all(),
            default => [['role' => $message->role->value, 'content' => $message->content]],
        });
    }

    /**
     * @return array{id: string, name: string, arguments: array<array-key, mixed>}
     */
    private static function toolCall(ToolCall $call): array
    {
        return ['id' => $call->id, 'name' => $call->name, 'arguments' => $call->arguments];
    }

    private static function size(File $file): int|null
    {
        $base64 = property_exists($file, 'base64') ? $file->base64 : null;

        if (is_string($base64)) {
            return intdiv(strlen(rtrim($base64, '=')) * 3, 4);
        }

        $path = property_exists($file, 'path') ? $file->path : null;

        if (is_string($path) && is_file($path)) {
            $size = filesize($path);

            return $size === false ? null : $size;
        }

        return null;
    }

    /**
     * @template TValue
     *
     * @param \Closure(): TValue $callback
     *
     * @return TValue|null
     */
    private static function guarded(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }
}
