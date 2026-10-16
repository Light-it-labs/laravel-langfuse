<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use Illuminate\Support\Facades\Log;

/**
 * The Python SDK's `ChatPromptClient`: a list of messages and placeholders, compiled into the
 * messages to send. A placeholder is filled with a list of messages passed under its name.
 *
 * @phpstan-type Message array{type: 'message', role: string, content: string}
 * @phpstan-type Placeholder array{type: 'placeholder', name: string}
 */
final readonly class ChatPrompt implements LinkablePrompt
{
    public const NOT_GIVEN = 'NOT_GIVEN';

    /**
     * @param list<Message|Placeholder> $prompt
     * @param array<string, mixed> $config
     * @param list<string> $labels
     * @param list<string> $tags
     */
    public function __construct(
        public string $name,
        public int $version,
        public array $prompt,
        public array $config = [],
        public array $labels = [],
        public array $tags = [],
        public string|null $commitMessage = null,
        public bool $isFallback = false,
    ) {
    }

    /**
     * Python's normalization of the messages Langfuse returns, or of a chat fallback: an item with
     * `type: placeholder` and a name is a placeholder, one with a role and content a message.
     *
     * @return list<Message|Placeholder>|null null when an item is neither
     */
    public static function normalize(mixed $messages): array|null
    {
        if (! is_array($messages) || ! array_is_list($messages)) {
            return null;
        }

        $normalized = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                return null;
            }

            if (($message['type'] ?? null) === 'placeholder' && is_string($message['name'] ?? null)) {
                $normalized[] = ['type' => 'placeholder', 'name' => $message['name']];
            } elseif (is_string($message['role'] ?? null) && is_string($message['content'] ?? null)) {
                $normalized[] = ['type' => 'message', 'role' => $message['role'], 'content' => $message['content']];
            } else {
                return null;
            }
        }

        return $normalized;
    }

    /**
     * Python's `compile(**kwargs)`: variables are substituted in every message, and a placeholder
     * passed as a list of messages expands into them, keeping their other fields (tool calls, say).
     * An unresolved placeholder stays in the list as it was.
     *
     * @return list<array<string, mixed>>
     */
    public function compile(mixed ...$variables): array
    {
        $compiled = [];
        $unresolved = [];

        foreach ($this->prompt as $message) {
            if ($message['type'] === 'message') {
                $compiled[] = [
                    'role' => $message['role'],
                    'content' => TemplateParser::compile($message['content'], $variables),
                ];

                continue;
            }

            $name = $message['name'];

            if (! array_key_exists($name, $variables)) {
                $compiled[] = $message;
                $unresolved[] = $name;

                continue;
            }

            $value = $variables[$name];

            if (! is_array($value) || ! array_is_list($value)) {
                $compiled[] = ['role' => self::NOT_GIVEN, 'content' => TemplateParser::stringify($value)];
                Log::warning("Placeholder '{$name}' must contain a list of chat messages, got " . get_debug_type($value));

                continue;
            }

            foreach ($value as $item) {
                if (is_array($item)) {
                    $compiled[] = $this->expand($item, $variables);
                } else {
                    $compiled[] = ['role' => self::NOT_GIVEN, 'content' => TemplateParser::stringify($value)];
                    Log::warning("Placeholder '{$name}' should contain a list of chat messages with 'role' and 'content' fields. Appended as string.");
                }
            }
        }

        if ($unresolved !== []) {
            Log::warning('Placeholders [' . implode(', ', $unresolved) . '] have not been resolved. Pass them as named arguments to compile().');
        }

        return $compiled;
    }

    /**
     * The variables in the messages, in order; placeholders are not variables.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        $names = [];

        foreach ($this->prompt as $message) {
            if ($message['type'] === 'message') {
                array_push($names, ...TemplateParser::variableNames($message['content']));
            }
        }

        return $names;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function isFallback(): bool
    {
        return $this->isFallback;
    }

    /**
     * A message passed for a placeholder, every field kept, with a role and compiled content.
     *
     * @param array<array-key, mixed> $message
     * @param array<array-key, mixed> $variables
     *
     * @return array<string, mixed>
     */
    private function expand(array $message, array $variables): array
    {
        $expanded = [];

        foreach ($message as $field => $value) {
            $expanded[(string) $field] = $value;
        }

        $content = $message['content'] ?? '';
        $expanded['role'] = $message['role'] ?? self::NOT_GIVEN;
        $expanded['content'] = TemplateParser::compile(is_string($content) ? $content : TemplateParser::stringify($content), $variables);

        return $expanded;
    }
}
