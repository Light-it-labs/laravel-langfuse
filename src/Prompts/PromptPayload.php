<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

/**
 * Turns a prompt as the Langfuse API returns it (and as it is cached) into a prompt object, rejecting
 * only what the Python SDK's model would: no name, no integer version, or a `prompt` of the wrong
 * shape for its type. Blank text is a valid prompt.
 */
final class PromptPayload
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public static function toPrompt(array $payload): TextPrompt|ChatPrompt|null
    {
        $name = $payload['name'] ?? null;
        $version = $payload['version'] ?? null;

        if (! is_string($name) || ! is_int($version)) {
            return null;
        }

        $config = is_array($payload['config'] ?? null) ? self::config($payload['config']) : [];
        $labels = self::strings($payload['labels'] ?? []);
        $tags = self::strings($payload['tags'] ?? []);
        $commitMessage = is_string($payload['commitMessage'] ?? null) ? $payload['commitMessage'] : null;

        if (($payload['type'] ?? null) === 'chat') {
            $messages = ChatPrompt::normalize($payload['prompt'] ?? null);

            return $messages === null ? null : new ChatPrompt($name, $version, $messages, $config, $labels, $tags, $commitMessage);
        }

        $text = $payload['prompt'] ?? null;

        return is_string($text) ? new TextPrompt($name, $version, $text, $config, $labels, $tags, $commitMessage) : null;
    }

    /**
     * What is cached: the payload rather than the object, so a deploy that changes the classes can
     * still read what an older one wrote.
     *
     * @return array{name: string, version: int, type: 'text'|'chat', prompt: string|list<array<string, string>>, config: array<string, mixed>, labels: list<string>, tags: list<string>, commitMessage: string|null}
     */
    public static function fromPrompt(TextPrompt|ChatPrompt $prompt): array
    {
        return [
            'name' => $prompt->name,
            'version' => $prompt->version,
            'type' => $prompt instanceof ChatPrompt ? 'chat' : 'text',
            'prompt' => $prompt->prompt,
            'config' => $prompt->config,
            'labels' => $prompt->labels,
            'tags' => $prompt->tags,
            'commitMessage' => $prompt->commitMessage,
        ];
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function config(array $config): array
    {
        $byName = [];

        foreach ($config as $key => $value) {
            $byName[(string) $key] = $value;
        }

        return $byName;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }
}
