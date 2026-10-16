<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Requests\GetPromptRequest;
use RuntimeException;
use Throwable;

/**
 * Serves an Agent's system instructions from Langfuse so they can be edited and versioned without
 * a deploy, falling back to the copy compiled into the Agent whenever Langfuse cannot answer.
 *
 * Unlike tracing, this sits in the request path, so the fallback is the feature rather than a
 * safety net: a Langfuse outage must cost the call its prompt version, never its ability to run.
 *
 * A resolved version is published to Context rather than returned, because the consumer that needs
 * it is the agent tracing, which reads it as a side effect of calling the Agent's instructions().
 *
 * Each outcome is kept for the life of the instance because the tracer and laravel/ai both call
 * instructions() on the same Agent, and with a cold cache during an outage every call would
 * otherwise wait out the connector's retries again.
 */
final class LangfusePrompts
{
    public const CONTEXT_PROMPT_NAME = 'langfuse.prompt_name';

    public const CONTEXT_PROMPT_VERSION = 'langfuse.prompt_version';

    /** @var array<string, array{text: string, version: int}|null> */
    private array $resolved = [];

    public function __construct(
        private readonly LangfuseConnector $connector,
    ) {
    }

    public function resolve(string $name, string $fallback): string
    {
        if (! Config::boolean('langfuse.prompts.enabled')) {
            return $this->fallBackTo($fallback);
        }

        if (array_key_exists($name, $this->resolved)) {
            $prompt = $this->resolved[$name];

            return $prompt === null ? $this->fallBackTo($fallback) : $this->publish($name, $prompt);
        }

        try {
            $prompt = $this->cached($name);
        } catch (Throwable $exception) {
            Log::warning('Could not resolve a Langfuse prompt.', [
                'prompt' => $name,
                'reason' => $exception->getMessage(),
            ]);

            $this->resolved[$name] = null;

            return $this->fallBackTo($fallback);
        }

        $this->resolved[$name] = $prompt;

        return $this->publish($name, $prompt);
    }

    /**
     * @param array{text: string, version: int} $prompt
     */
    private function publish(string $name, array $prompt): string
    {
        Context::add(self::CONTEXT_PROMPT_NAME, $name);
        Context::add(self::CONTEXT_PROMPT_VERSION, $prompt['version']);

        return $prompt['text'];
    }

    /**
     * @return array{text: string, version: int}
     */
    private function cached(string $name): array
    {
        $label = Config::string('langfuse.prompts.label');

        /** @var array{text: string, version: int} */
        return Cache::flexible(
            "langfuse.prompt.{$label}.{$name}",
            [
                Config::integer('langfuse.prompts.fresh_seconds'),
                Config::integer('langfuse.prompts.stale_seconds'),
            ],
            fn (): array => $this->fetch($name, $label),
        );
    }

    /**
     * @return array{text: string, version: int}
     */
    private function fetch(string $name, string $label): array
    {
        $response = $this->connector->send(new GetPromptRequest($name, $label));

        if ($response->failed()) {
            throw new RuntimeException("Langfuse answered with status {$response->status()}.");
        }

        $text = $response->json('prompt');
        $version = $response->json('version');

        if (! is_string($text) || trim($text) === '' || ! is_int($version)) {
            throw new RuntimeException('Langfuse returned a prompt without usable text or version.');
        }

        return ['text' => $text, 'version' => $version];
    }

    private function fallBackTo(string $fallback): string
    {
        Context::forget(self::CONTEXT_PROMPT_NAME);
        Context::forget(self::CONTEXT_PROMPT_VERSION);

        return $fallback;
    }
}
