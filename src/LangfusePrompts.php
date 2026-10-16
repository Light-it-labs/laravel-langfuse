<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Container\Container;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Lightit\Langfuse\Prompts\ChatPrompt;
use Lightit\Langfuse\Prompts\FailedPromptFetches;
use Lightit\Langfuse\Prompts\PromptCache;
use Lightit\Langfuse\Prompts\PromptManagementDisabled;
use Lightit\Langfuse\Prompts\PromptNotFound;
use Lightit\Langfuse\Prompts\PromptPayload;
use Lightit\Langfuse\Prompts\PromptQuery;
use Lightit\Langfuse\Prompts\PromptRequestFailed;
use Lightit\Langfuse\Prompts\TextPrompt;
use Lightit\Langfuse\Requests\CreatePromptRequest;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Lightit\Langfuse\Requests\UpdatePromptVersionRequest;
use Lightit\Langfuse\Support\Settings;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Throwable;

use function Illuminate\Support\defer;

/**
 * The Python SDK's prompt management: `get_prompt` with its cache, retries and fallback, plus
 * `create_prompt`, `update_prompt` and `clear_prompt_cache`.
 *
 * Unlike tracing, fetching a prompt sits in the request path, so it is gated by
 * `langfuse.prompts.enabled`; switched off, every fetch fails as if Langfuse were down.
 *
 * A prompt Langfuse served is also published to hidden Context, where the agent tracing picks it up
 * after calling an Agent's instructions() and links the run's generations to it: laravel/ai has no
 * per-call `langfuse_prompt=` to pass it through. A fallback is never linked.
 *
 * Bound as a singleton; what belongs to one unit of work is resolved per call from the current
 * container, as under Octane this instance outlives the request that built it.
 */
final class LangfusePrompts
{
    public const CONTEXT_PROMPT_NAME = 'langfuse.prompt_name';

    public const CONTEXT_PROMPT_VERSION = 'langfuse.prompt_version';

    private const DEFAULT_MAX_RETRIES = 2;

    private const MAX_RETRIES_UPPER_BOUND = 4;

    private readonly PromptCache $cache;

    public function __construct(
        private readonly LangfuseConnector $connector,
    ) {
        $this->cache = new PromptCache();
    }

    /**
     * Python's `get_prompt`. A cached prompt is served fresh for `cacheTtlSeconds` (0 disables the
     * cache) and then stale while it is refreshed after the unit of work. With nothing cached and
     * Langfuse failing, a `fallback` (text, or chat messages) is served as an `isFallback` prompt;
     * without one, the failure is thrown, as Python's is.
     *
     * @param 'text'|'chat' $type the fallback's type; a fetched prompt keeps the type Langfuse gives it
     * @param string|list<array<string, mixed>>|null $fallback
     *
     * @throws PromptRequestFailed|PromptManagementDisabled when nothing is cached and there is no fallback
     * @throws InvalidArgumentException on a call Python rejects too
     */
    public function getPrompt(
        string $name,
        int|null $version = null,
        string|null $label = null,
        string $type = 'text',
        int|null $cacheTtlSeconds = null,
        string|array|null $fallback = null,
        int|null $maxRetries = null,
        int|float|null $fetchTimeoutSeconds = null,
    ): TextPrompt|ChatPrompt {
        if ($version !== null && $label !== null) {
            throw new InvalidArgumentException('Cannot specify both version and label at the same time.');
        }

        if ($name === '') {
            throw new InvalidArgumentException('Prompt name cannot be empty.');
        }

        $fallbackPrompt = $this->fallback($name, $version, $label, $type, $fallback);

        $query = new PromptQuery(
            name: $name,
            version: $version,
            label: $label ?? ($version === null ? $this->defaultLabel() : null),
            cacheTtlSeconds: $cacheTtlSeconds,
            maxRetries: $maxRetries === null ? self::DEFAULT_MAX_RETRIES : min(max($maxRetries, 0), self::MAX_RETRIES_UPPER_BOUND),
            fetchTimeoutSeconds: $fetchTimeoutSeconds === null ? null : (float) $fetchTimeoutSeconds,
        );

        try {
            $prompt = $this->served($query);
        } catch (PromptRequestFailed|PromptManagementDisabled $exception) {
            if ($fallbackPrompt === null) {
                $this->unlink();

                throw $exception;
            }

            if ($exception instanceof PromptRequestFailed) {
                Log::warning("Returning fallback prompt for '{$query->key()}' due to fetch error: {$exception->getMessage()}");
            }

            $prompt = $fallbackPrompt;
        }

        $this->link($prompt);

        return $prompt;
    }

    /**
     * The template text of a text prompt, or `$fallback` whenever Langfuse can't serve one. Kept for
     * Agents written before `getPrompt()`; it never throws.
     */
    public function resolve(string $name, string $fallback): string
    {
        try {
            $prompt = $this->getPrompt($name, fallback: $fallback);
        } catch (Throwable) {
            $this->unlink();

            return $fallback;
        }

        if ($prompt instanceof TextPrompt) {
            return $prompt->prompt;
        }

        Log::warning("Langfuse prompt '{$name}' is a chat prompt; resolve() serves text prompts only, so the fallback is used.");
        $this->unlink();

        return $fallback;
    }

    /**
     * Python's `create_prompt`: a new version of the prompt, after which every cached copy of it is
     * fetched again.
     *
     * @param string|list<array<string, mixed>> $prompt
     * @param list<string> $labels
     * @param list<string>|null $tags
     * @param 'text'|'chat' $type
     * @param array<string, mixed>|null $config
     *
     * @throws PromptRequestFailed|InvalidArgumentException
     */
    public function createPrompt(
        string $name,
        string|array $prompt,
        array $labels = [],
        array|null $tags = null,
        string $type = 'text',
        array|null $config = null,
        string|null $commitMessage = null,
    ): TextPrompt|ChatPrompt {
        if ($type === 'chat' && ! is_array($prompt)) {
            throw new InvalidArgumentException("For 'chat' type, 'prompt' must be a list of chat messages with role and content attributes.");
        }

        if ($type !== 'chat' && ! is_string($prompt)) {
            throw new InvalidArgumentException("For 'text' type, 'prompt' must be a string.");
        }

        $payload = array_filter([
            'name' => $name,
            'prompt' => $prompt,
            'config' => $config ?: (object) [],
            'type' => $type === 'chat' ? 'chat' : null,
            'labels' => $labels,
            'tags' => $tags,
            'commitMessage' => $commitMessage,
        ], static fn (mixed $value): bool => $value !== null);

        $created = $this->authored(new CreatePromptRequest($payload), $name);
        $this->forgetCached($name);

        return $created;
    }

    /**
     * Python's `update_prompt`: moves labels onto one version of the prompt, after which every
     * cached copy of it is fetched again.
     *
     * @param list<string> $newLabels
     *
     * @throws PromptRequestFailed
     */
    public function updatePrompt(string $name, int $version, array $newLabels = []): TextPrompt|ChatPrompt
    {
        $updated = $this->authored(new UpdatePromptVersionRequest($name, $version, $newLabels), $name);
        $this->forgetCached($name);

        return $updated;
    }

    /**
     * Python's `clear_prompt_cache`.
     */
    public function clearPromptCache(): void
    {
        $this->cache->clear();
        $this->failures()->forget();
    }

    /**
     * The link exists for the agent tracing in this process; a job dispatched while it is set must
     * not carry it to a worker.
     */
    public static function keepLinkOutOfQueuedJobs(ContextDehydrating $event): void
    {
        $event->context->forgetHidden(self::CONTEXT_PROMPT_NAME);
        $event->context->forgetHidden(self::CONTEXT_PROMPT_VERSION);
    }

    private function served(PromptQuery $query): TextPrompt|ChatPrompt
    {
        if (! Settings::flag('langfuse.prompts.enabled', false)) {
            throw new PromptManagementDisabled("Prompt management is disabled (langfuse.prompts.enabled), so '{$query->key()}' cannot be fetched.");
        }

        $cached = $query->cacheTtlSeconds === 0 ? null : $this->cache->get($query);

        if ($cached === null) {
            $failures = $this->failures();
            $failure = $failures->find($query->key());

            if ($failure !== null) {
                throw $failure;
            }

            try {
                return $this->fetchAndCache($query);
            } catch (PromptRequestFailed $exception) {
                $failures->record($query->key(), $query->name, $exception);

                throw $exception;
            }
        }

        if (PromptCache::isExpired($cached['expiresAt'])) {
            $this->refreshLater($query, $cached['token']);
        }

        return $cached['prompt'];
    }

    /**
     * Python refreshes on a background thread; PHP has none, so the refresh runs after the response,
     * job or command. A failure there is logged, as Python's refresh thread does, and never reaches
     * the app's exception handler.
     */
    private function refreshLater(PromptQuery $query, string $staleToken): void
    {
        defer(function () use ($query, $staleToken): void {
            try {
                $current = $this->cache->get($query);

                if ($current !== null && $current['token'] !== $staleToken && ! PromptCache::isExpired($current['expiresAt'])) {
                    return;
                }

                $this->fetchAndCache($query);
            } catch (Throwable $exception) {
                Log::warning("Langfuse prompt '{$query->key()}' could not be refreshed; the cached version stays: {$exception->getMessage()}");
            }
        }, "langfuse.prompt.refresh.{$query->key()}");
    }

    /**
     * Python's `backoff.constant` around the fetch: every failure is retried after a second. A 404
     * that survives the retries evicts the cached copy.
     */
    private function fetchAndCache(PromptQuery $query): TextPrompt|ChatPrompt
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $prompt = $this->fetch($query);

                break;
            } catch (PromptRequestFailed $exception) {
                if ($attempt <= $query->maxRetries) {
                    Sleep::sleep(1);

                    continue;
                }

                if ($exception instanceof PromptNotFound) {
                    Log::warning("Prompt '{$query->key()}' not found during refresh, evicting from cache.");
                    $this->cache->forget($query);
                } else {
                    Log::error("Error while fetching prompt '{$query->key()}': {$exception->getMessage()}");
                }

                throw $exception;
            }
        }

        $this->cache->put($query, $prompt);

        return $prompt;
    }

    private function fetch(PromptQuery $query): TextPrompt|ChatPrompt
    {
        $response = $this->send(new GetPromptRequest($query->name, $query->version, $query->label, $query->fetchTimeoutSeconds));

        return $this->prompt($response);
    }

    private function authored(Request $request, string $name): TextPrompt|ChatPrompt
    {
        try {
            return $this->prompt($this->send($request));
        } catch (PromptRequestFailed $exception) {
            Log::error("Error while writing Langfuse prompt '{$name}': {$exception->getMessage()}");

            throw $exception;
        }
    }

    private function send(Request $request): Response
    {
        try {
            $response = $this->connector->send($request);
        } catch (Throwable $exception) {
            if (! $exception instanceof RequestException) {
                throw new PromptRequestFailed("Could not reach Langfuse: {$exception->getMessage()}", null, $exception);
            }

            $response = $exception->getResponse();
        }

        return match (true) {
            $response->status() === 404 => throw new PromptNotFound('Langfuse answered with status 404.', 404),
            $response->failed() => throw new PromptRequestFailed("Langfuse answered with status {$response->status()}.", $response->status()),
            default => $response,
        };
    }

    private function prompt(Response $response): TextPrompt|ChatPrompt
    {
        try {
            $payload = $response->json();
        } catch (Throwable) {
            $payload = null;
        }

        $prompt = is_array($payload) ? PromptPayload::toPrompt($payload) : null;

        return $prompt ?? throw new PromptRequestFailed('Langfuse returned a payload that is not a prompt.', $response->status());
    }

    /**
     * Python's fallback client: version 0 unless one was asked for, and the requested label.
     *
     * @param string|list<array<string, mixed>>|null $fallback
     */
    private function fallback(string $name, int|null $version, string|null $label, string $type, string|array|null $fallback): TextPrompt|ChatPrompt|null
    {
        if (! in_array($type, ['text', 'chat'], true)) {
            throw new InvalidArgumentException("The prompt type must be 'text' or 'chat', got '{$type}'.");
        }

        // Python's `if fallback:`, so an empty string or list is no fallback.
        if ($fallback === null || $fallback === '' || $fallback === []) {
            return null;
        }

        $labels = $label === null ? [] : [$label];

        if ($type === 'text') {
            return is_string($fallback)
                ? new TextPrompt($name, $version ?? 0, $fallback, labels: $labels, isFallback: true)
                : throw new InvalidArgumentException('A text prompt needs a string fallback.');
        }

        $messages = ChatPrompt::normalize($fallback);

        return $messages !== null
            ? new ChatPrompt($name, $version ?? 0, $messages, labels: $labels, isFallback: true)
            : throw new InvalidArgumentException('A chat prompt needs a fallback that is a list of messages (role and content) or placeholders (type "placeholder" and a name).');
    }

    /**
     * Python has no app-wide label; an app may set one, used when a call names neither a version
     * nor a label. Unset, Langfuse serves `production`.
     */
    private function defaultLabel(): string|null
    {
        $label = Settings::text('langfuse.prompts.label');

        return $label === '' ? null : $label;
    }

    private function link(TextPrompt|ChatPrompt $prompt): void
    {
        if ($prompt->isFallback) {
            $this->unlink();

            return;
        }

        Context::addHidden(self::CONTEXT_PROMPT_NAME, $prompt->name);
        Context::addHidden(self::CONTEXT_PROMPT_VERSION, $prompt->version);
    }

    private function unlink(): void
    {
        Context::forgetHidden(self::CONTEXT_PROMPT_NAME);
        Context::forgetHidden(self::CONTEXT_PROMPT_VERSION);
    }

    private function forgetCached(string $name): void
    {
        $this->cache->invalidate($name);
        $this->failures()->forget($name);
    }

    private function failures(): FailedPromptFetches
    {
        return Container::getInstance()->make(FailedPromptFetches::class);
    }
}
