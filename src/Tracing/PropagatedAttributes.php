<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Illuminate\Support\Facades\Log;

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
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * @param array<int, string> $tags
     * @param array<string, mixed> $metadata
     */
    public static function make(
        string|null $userId = null,
        string|null $sessionId = null,
        array $tags = [],
        array $metadata = [],
        string|null $version = null,
        string|null $traceName = null,
        string|null $environment = null,
    ): self {
        return new self(
            userId: self::asciiString('userId', $userId),
            sessionId: self::asciiString('sessionId', $sessionId),
            tags: array_values(array_filter(
                array_unique($tags),
                static fn (string $tag): bool => self::boundedString('tags', $tag) !== null,
            )),
            metadata: self::metadata($metadata),
            version: self::boundedString('version', $version),
            traceName: self::boundedString('traceName', $traceName),
            environment: self::environment($environment),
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
        );
    }

    public function isEmpty(): bool
    {
        return $this == self::none();
    }

    /**
     * @return array{userId: string|null, sessionId: string|null, tags: list<string>, metadata: array<string, mixed>, version: string|null, traceName: string|null, environment: string|null}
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
        );
    }

    public static function isValidEnvironment(string $environment): bool
    {
        return strlen($environment) <= self::MAX_ENVIRONMENT_LENGTH
            && preg_match(self::ENVIRONMENT_PATTERN, $environment) === 1;
    }

    private static function boundedString(string $attribute, string|null $value): string|null
    {
        if ($value === null) {
            return null;
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            return self::drop($attribute, 'it is longer than ' . self::MAX_LENGTH . ' characters');
        }

        return $value;
    }

    private static function asciiString(string $attribute, string|null $value): string|null
    {
        if ($value !== null && ! mb_check_encoding($value, 'ASCII')) {
            return self::drop($attribute, 'it is not US-ASCII');
        }

        return self::boundedString($attribute, $value);
    }

    private static function environment(string|null $environment): string|null
    {
        if ($environment === null || self::isValidEnvironment($environment)) {
            return $environment;
        }

        return self::drop('environment', 'it must match ' . self::ENVIRONMENT_PATTERN . ' within 40 characters');
    }

    /**
     * Each value travels JSON-encoded, so the limit applies to the encoded form, as in Python.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function metadata(array $metadata): array
    {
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

            $kept[$key] = $value;
        }

        return $kept;
    }

    private static function drop(string $attribute, string $reason): null
    {
        Log::warning("Dropped the propagated Langfuse attribute {$attribute} because {$reason}.");

        return null;
    }
}
