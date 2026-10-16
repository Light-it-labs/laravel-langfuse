<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support;

use Lightit\Langfuse\Prompts\LinkablePrompt;

/**
 * A prompt as prompt management hands it over, without fetching one.
 */
final readonly class FakePrompt implements LinkablePrompt
{
    public function __construct(
        private string $name,
        private int $version,
        private bool $fallback = false,
    ) {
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
        return $this->fallback;
    }
}
