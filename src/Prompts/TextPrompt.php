<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

/**
 * The Python SDK's `TextPromptClient`: a text prompt served by Langfuse, or the fallback compiled
 * into the build when Langfuse couldn't answer (`isFallback`), which is never linked to a trace.
 */
final readonly class TextPrompt implements LinkablePrompt
{
    /**
     * @param array<string, mixed> $config
     * @param list<string> $labels
     * @param list<string> $tags
     */
    public function __construct(
        public string $name,
        public int $version,
        public string $prompt,
        public array $config = [],
        public array $labels = [],
        public array $tags = [],
        public string|null $commitMessage = null,
        public bool $isFallback = false,
    ) {
    }

    /**
     * Python's `compile(**kwargs)`; pass the variables as named arguments (`compile(tone: 'terse')`)
     * or spread an array (`compile(...$variables)`).
     */
    public function compile(mixed ...$variables): string
    {
        return TemplateParser::compile($this->prompt, $variables);
    }

    /**
     * @return list<string>
     */
    public function variables(): array
    {
        return TemplateParser::variableNames($this->prompt);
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
}
