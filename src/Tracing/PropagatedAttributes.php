<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Prompts\LinkablePrompt;

/**
 * The Python SDK's `propagate_attributes`: trace-level values stamped on every observation started
 * inside the scope, because Langfuse v4 aggregates per observation and an observation without
 * `user.id` is invisible to per-user cost views. An invalid value is dropped with a warning and
 * never thrown, so tracing can't break the caller.
 */
final readonly class PropagatedAttributes
{
    public const MAX_LENGTH = 200;

    private const MAX_ENVIRONMENT_LENGTH = 40;

    private const ENVIRONMENT_PATTERN = '/^(?!langfuse)[a-z0-9_-]+$/';

    /**
     * @param list<string> $tags
     * @param array<string, mixed> $metadata
     */
    private function __construct(
        public string|null $userId = null,
        public string|null $sessionId = null,
        public array $tags = [],
        public array $metadata = [],
        public string|null $version = null,
        public string|null $traceName = null,
        public string|null $environment = null,
        public string|null $promptName = null,
        public int|null $promptVersion = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * Every argument is checked at run time rather than by its type, because a wrong value from the
     * app (a null tag, a numeric user id) must be dropped with a warning, as in Python, and never
     * surface as a `TypeError`.
     *
     * @param string|null $userId
     * @param string|null $sessionId
     * @param array<int, string> $tags
     * @param array<string, mixed> $metadata
     * @param string|null $version
     * @param string|null $traceName
     * @param string|null $environment
     * @param LinkablePrompt|array{name?: mixed, version?: mixed, isFallback?: mixed}|null $prompt
     */
    public static function make(
        mixed $userId = null,
        mixed $sessionId = null,
        mixed $tags = [],
        mixed $metadata = [],
        mixed $version = null,
        mixed $traceName = null,
        mixed $environment = null,
        mixed $prompt = null,
    ): self {
        [$promptName, $promptVersion] = self::prompt($prompt);

        return new self(
            userId: self::boundedString('userId', $userId),
            sessionId: self::boundedString('sessionId', $sessionId),
            tags: self::tags($tags),
            metadata: self::metadata($metadata),
            version: self::boundedString('version', $version),
            traceName: self::boundedString('traceName', $traceName),
            environment: self::environment($environment),
            promptName: $promptName,
            promptVersion: $promptVersion,
        );
    }

    /**
     * Nested scopes refine the outer one: the inner value wins, tags are a union and metadata merges
     * per key.
     */
    public function merge(self $inner): self
    {
        return new self(
            userId: $inner->userId ?? $this->userId,
            sessionId: $inner->sessionId ?? $this->sessionId,
            tags: array_values(array_unique([...$this->tags, ...$inner->tags])),
            metadata: [...$this->metadata, ...$inner->metadata],
            version: $inner->version ?? $this->version,
            traceName: $inner->traceName ?? $this->traceName,
            environment: $inner->environment ?? $this->environment,
            promptName: $inner->promptName === null ? $this->promptName : $inner->promptName,
            promptVersion: $inner->promptName === null ? $this->promptVersion : $inner->promptVersion,
        );
    }

    public function isEmpty(): bool
    {
        return $this == self::none();
    }

    /**
     * @return array{userId: string|null, sessionId: string|null, tags: list<string>, metadata: array<string, mixed>, version: string|null, traceName: string|null, environment: string|null, promptName: string|null, promptVersion: int|null}
     */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'sessionId' => $this->sessionId,
            'tags' => $this->tags,
            'metadata' => $this->metadata,
            'version' => $this->version,
            'traceName' => $this->traceName,
            'environment' => $this->environment,
            'promptName' => $this->promptName,
            'promptVersion' => $this->promptVersion,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        $string = static fn (string $key): string|null => is_string($values[$key] ?? null) ? $values[$key] : null;
        $tags = is_array($values['tags'] ?? null) ? array_filter($values['tags'], is_string(...)) : [];
        $metadata = is_array($values['metadata'] ?? null) ? $values['metadata'] : [];

        return self::make(
            userId: $string('userId'),
            sessionId: $string('sessionId'),
            tags: array_values($tags),
            metadata: array_filter($metadata, is_string(...), ARRAY_FILTER_USE_KEY),
            version: $string('version'),
            traceName: $string('traceName'),
            environment: $string('environment'),
            prompt: isset($values['promptName']) ? ['name' => $values['promptName'], 'version' => $values['promptVersion'] ?? null] : null,
        );
    }

    public static function isValidEnvironment(string $environment): bool
    {
        return strlen($environment) <= self::MAX_ENVIRONMENT_LENGTH
            && preg_match(self::ENVIRONMENT_PATTERN, $environment) === 1;
    }

    private static function boundedString(string $attribute, mixed $value): string|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            return self::drop($attribute, 'it is not a string');
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            return self::drop($attribute, 'it is longer than ' . self::MAX_LENGTH . ' characters');
        }

        return $value;
    }

    /**
     * Each tag is checked alone, so one bad tag doesn't cost the others.
     *
     * @return list<string>
     */
    private static function tags(mixed $tags): array
    {
        if (! is_array($tags)) {
            self::drop('tags', 'it is not a list');

            return [];
        }

        $kept = [];

        foreach ($tags as $tag) {
            $tag = $tag === null ? self::drop('tags', 'it is not a string') : self::boundedString('tags', $tag);

            if ($tag !== null && ! in_array($tag, $kept, true)) {
                $kept[] = $tag;
            }
        }

        return $kept;
    }

    /**
     * Python's `_extract_propagated_prompt`: a fallback is never linked, there being no Langfuse
     * version to point at, and a digit-string version counts as the integer.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private static function prompt(mixed $prompt): array
    {
        if ($prompt === null) {
            return [null, null];
        }

        if ($prompt instanceof LinkablePrompt) {
            [$name, $version, $fallback] = [$prompt->name(), $prompt->version(), $prompt->isFallback()];
        } elseif (is_array($prompt)) {
            [$name, $version, $fallback] = [$prompt['name'] ?? null, $prompt['version'] ?? null, (bool) ($prompt['isFallback'] ?? false)];
        } else {
            self::drop('prompt', 'it is not a Langfuse prompt');

            return [null, null];
        }

        if ($fallback) {
            return [null, null];
        }

        if (! is_string($name) || $name === '') {
            self::drop('prompt', 'it has no name');

            return [null, null];
        }

        if (is_string($version) && ctype_digit($version)) {
            $version = (int) $version;
        }

        if (! is_int($version)) {
            self::drop('prompt', 'it has no integer version');

            return [null, null];
        }

        return [$name, $version];
    }

    private static function environment(mixed $environment): string|null
    {
        if ($environment === null) {
            return null;
        }

        if (! is_string($environment)) {
            return self::drop('environment', 'it is not a string');
        }

        if (self::isValidEnvironment($environment)) {
            return $environment;
        }

        return self::drop('environment', 'it must match ' . self::ENVIRONMENT_PATTERN . ' within 40 characters');
    }

    /**
     * Each value travels JSON-encoded, so the limit applies to the encoded form, as in Python.
     *
     * @return array<string, mixed>
     */
    private static function metadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            self::drop('metadata', 'it is not a key-value map');

            return [];
        }

        $kept = [];

        foreach ($metadata as $key => $value) {
            if ($value === null) {
                continue;
            }

            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($encoded === false || mb_strlen($encoded) > self::MAX_LENGTH) {
                self::drop("metadata.{$key}", 'its JSON form is not encodable within ' . self::MAX_LENGTH . ' characters');

                continue;
            }

            $kept[(string) $key] = $value;
        }

        return $kept;
    }

    private static function drop(string $attribute, string $reason): null
    {
        Log::warning("Dropped the propagated Langfuse attribute {$attribute} because {$reason}.");

        return null;
    }
}
