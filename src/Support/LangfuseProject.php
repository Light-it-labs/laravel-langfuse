<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Support;

use Illuminate\Support\Facades\Cache;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\GetProjectsRequest;
use RuntimeException;

/**
 * The Langfuse project the configured keys belong to, which Python's `get_trace_url` and
 * `auth_check` read from `GET /api/public/projects`. Python memoises the id on its long-lived
 * client; here it is memoised per process and in the app's cache, so a deploy pays for the lookup
 * once rather than every request.
 */
final class LangfuseProject
{
    /** @var array<string, string> */
    private static array $ids = [];

    public function __construct(private readonly LangfuseConnector $connector)
    {
    }

    public static function hasKeys(): bool
    {
        return Settings::text('langfuse.public_key') !== '' && Settings::text('langfuse.secret_key') !== '';
    }

    public function baseUrl(): string
    {
        return rtrim($this->connector->resolveBaseUrl(), '/');
    }

    /**
     * Null when the keys have no project.
     *
     * @throws RuntimeException when Langfuse can't be reached or rejects the keys
     */
    public function id(): string|null
    {
        $key = 'langfuse.project_id.' . hash('sha256', $this->baseUrl() . '|' . Settings::text('langfuse.public_key'));

        if (isset(self::$ids[$key])) {
            return self::$ids[$key];
        }

        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return self::$ids[$key] = $cached;
        }

        $projects = $this->projects();
        $id = $projects[0]['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        Cache::forever($key, $id);

        return self::$ids[$key] = $id;
    }

    /**
     * @throws RuntimeException when Langfuse can't be reached or rejects the keys
     *
     * @return list<array<array-key, mixed>>
     */
    public function projects(): array
    {
        $response = $this->connector->send(new GetProjectsRequest());

        if ($response->failed()) {
            throw new RuntimeException("Langfuse answered the projects lookup with status {$response->status()}.");
        }

        $data = $response->json('data');

        return is_array($data) ? array_values(array_filter($data, is_array(...))) : [];
    }

    /**
     * @internal For tests: forgets the ids memoised in this process.
     */
    public static function forget(): void
    {
        self::$ids = [];
    }
}
