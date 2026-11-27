<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Support\ExceptionContext;
use Lightit\Langfuse\Support\Settings;
use Throwable;

/**
 * The Python SDK's prompt cache on Laravel's cache store, so every worker shares it. An entry is
 * fresh for its TTL and then served stale while it is refreshed; unlike Python's in-process cache,
 * a shared store needs a ceiling, so a stale entry lives `langfuse.prompts.stale_seconds` more.
 *
 * Keys carry the Langfuse project, since two projects may share one store, and two generation
 * tokens that clearing the cache or changing a prompt replace: a store cannot list its keys, so
 * entries are orphaned rather than deleted. A failing store is read as a miss and never thrown.
 *
 * @internal
 */
final class PromptCache
{
    private const PREFIX = 'langfuse.prompt.';

    /**
     * @return array{prompt: TextPrompt|ChatPrompt, expiresAt: int, token: string}|null
     */
    public function get(PromptQuery $query): array|null
    {
        try {
            $entry = Cache::get($this->key($query));
        } catch (Throwable $exception) {
            $this->warn('read', $query, $exception);

            return null;
        }

        if (! is_array($entry) || ! is_array($entry['prompt'] ?? null) || ! is_int($entry['expiresAt'] ?? null) || ! is_string($entry['token'] ?? null)) {
            return null;
        }

        $prompt = PromptPayload::toPrompt($entry['prompt']);

        return $prompt === null ? null : ['prompt' => $prompt, 'expiresAt' => $entry['expiresAt'], 'token' => $entry['token']];
    }

    public function put(PromptQuery $query, TextPrompt|ChatPrompt $prompt): void
    {
        $ttl = $query->ttlSeconds();
        $stale = (int) Settings::number('langfuse.prompts.stale_seconds', 86_400.0, 0.0);

        try {
            Cache::put($this->key($query), [
                'prompt' => PromptPayload::fromPrompt($prompt),
                'expiresAt' => Carbon::now()->getTimestamp() + $ttl,
                'token' => bin2hex(random_bytes(8)),
            ], max(1, $ttl + $stale));
        } catch (Throwable $exception) {
            $this->warn('write', $query, $exception);
        }
    }

    public function forget(PromptQuery $query): void
    {
        try {
            Cache::forget($this->key($query));
        } catch (Throwable $exception) {
            $this->warn('evict', $query, $exception);
        }
    }

    public static function isExpired(int $expiresAt): bool
    {
        return Carbon::now()->getTimestamp() > $expiresAt;
    }

    /**
     * Every cached version and label of the prompt, as Python's `invalidate(name)`.
     */
    public function invalidate(string $name): void
    {
        $this->renew($this->nameGenerationKey($name));
    }

    public function clear(): void
    {
        $this->renew($this->projectPrefix() . 'generation');
    }

    private function key(PromptQuery $query): string
    {
        $global = $this->projectPrefix() . 'generation';
        $byName = $this->nameGenerationKey($query->name);
        $generations = Cache::many([$global, $byName]);

        return $this->projectPrefix() . hash('xxh128', implode("\0", [
            $this->text($generations[$global] ?? null),
            $this->text($generations[$byName] ?? null),
            $query->key(),
        ]));
    }

    private function nameGenerationKey(string $name): string
    {
        return $this->projectPrefix() . 'generation.' . hash('xxh128', $name);
    }

    private function projectPrefix(): string
    {
        return self::PREFIX . substr(hash('xxh128', Settings::text('langfuse.host') . "\0" . Settings::text('langfuse.public_key')), 0, 12) . '.';
    }

    private function renew(string $generationKey): void
    {
        try {
            Cache::forever($generationKey, bin2hex(random_bytes(8)));
        } catch (Throwable $exception) {
            Log::warning('Could not clear the Langfuse prompt cache.', ExceptionContext::of($exception));
        }
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function warn(string $operation, PromptQuery $query, Throwable $exception): void
    {
        Log::warning("Could not {$operation} the cached Langfuse prompt '{$query->key()}'.", ExceptionContext::of($exception));
    }
}
