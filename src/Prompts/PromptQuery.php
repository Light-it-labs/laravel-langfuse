<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use Lightit\Langfuse\Support\Settings;

/**
 * One `getPrompt()` call's selection and fetch options.
 *
 * @internal
 */
final readonly class PromptQuery
{
    public function __construct(
        public string $name,
        public int|null $version,
        public string|null $label,
        public int|null $cacheTtlSeconds,
        public int $maxRetries,
        public float|null $fetchTimeoutSeconds,
    ) {
    }

    /**
     * The Python SDK's cache key, which also names the prompt in its log lines: neither a version nor
     * a label means the prompt Langfuse serves by default, the `production` label.
     */
    public function key(): string
    {
        return match (true) {
            $this->version !== null => "{$this->name}-version:{$this->version}",
            $this->label !== null => "{$this->name}-label:{$this->label}",
            default => "{$this->name}-label:production",
        };
    }

    public function ttlSeconds(): int
    {
        return $this->cacheTtlSeconds ?? (int) Settings::number('langfuse.prompts.fresh_seconds', 60.0);
    }
}
