<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

/**
 * @internal The API a laravel/ai text driver speaks, which decides how the Python SDK would record
 * the call: its OpenAI integration covers the Responses and Chat Completions APIs, whatever the
 * base URL, and has nothing for the native ones.
 */
enum WireApi
{
    case Responses;
    case ChatCompletions;
    case Native;

    public static function of(string $driver): self
    {
        return match ($driver) {
            'openai', 'azure', 'xai' => self::Responses,
            'groq', 'mistral', 'deepseek', 'openrouter', 'openai-compatible' => self::ChatCompletions,
            default => self::Native,
        };
    }

    public function isOpenAi(): bool
    {
        return $this !== self::Native;
    }
}
