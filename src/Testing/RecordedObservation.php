<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use Carbon\CarbonImmutable;
use Lightit\Langfuse\Otel\LangfuseAttributes;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;

/**
 * One exported observation, decoded into the shape Langfuse reads it back as, so a test asserts
 * what the UI and the API would show rather than raw span attributes.
 */
final readonly class RecordedObservation
{
    /**
     * @param array<string, mixed> $metadata flattened to dotted keys, as Langfuse stores it
     * @param array<string, mixed> $modelParameters
     * @param array<string, int> $usageDetails
     * @param list<string> $tags
     */
    public function __construct(
        public string $id,
        public string $traceId,
        public string|null $parentId,
        public string $name,
        public ObservationType $type,
        public ObservationLevel $level,
        public string|null $statusMessage,
        public mixed $input,
        public mixed $output,
        public array $metadata,
        public string|null $model,
        public array $modelParameters,
        public array $usageDetails,
        public string|null $promptName,
        public int|null $promptVersion,
        public string|null $userId,
        public string|null $sessionId,
        public array $tags,
        public string|null $version,
        public string $environment,
        public string|null $release,
        public string|null $traceName,
        public bool $public,
        public CarbonImmutable $startTime,
        public CarbonImmutable $endTime,
        public CarbonImmutable|null $completionStartTime,
    ) {
    }

    public static function fromSpan(OtelSpan $span): self
    {
        $rendered = $span->toArray();
        $attributes = self::attributes($rendered['attributes'] ?? []);

        $string = static fn (string $key): string|null => is_string($attributes[$key] ?? null) && $attributes[$key] !== ''
            ? $attributes[$key]
            : null;
        $json = static function (string $key) use ($string): array {
            $decoded = json_decode($string($key) ?? '', true);

            return is_array($decoded) ? $decoded : [];
        };

        $traceMetadata = [];
        $observationMetadata = [];

        foreach (ReadBack::wholeMetadata($attributes[LangfuseAttributes::OBSERVATION_METADATA] ?? null) as $key => $value) {
            $observationMetadata[$key] = $value;
        }

        foreach ($attributes as $key => $value) {
            if (str_starts_with($key, LangfuseAttributes::TRACE_METADATA_PREFIX) && is_string($value)) {
                $traceMetadata[substr($key, strlen(LangfuseAttributes::TRACE_METADATA_PREFIX))] = $value;
            }

            if (str_starts_with($key, LangfuseAttributes::OBSERVATION_METADATA_PREFIX) && is_string($value)) {
                $observationMetadata[substr($key, strlen(LangfuseAttributes::OBSERVATION_METADATA_PREFIX))] = $value;
            }
        }

        $level = $string(LangfuseAttributes::OBSERVATION_LEVEL);
        $completionStart = json_decode($string(LangfuseAttributes::OBSERVATION_COMPLETION_START_TIME) ?? 'null');
        $promptVersion = $attributes[LangfuseAttributes::OBSERVATION_PROMPT_VERSION] ?? null;
        $tags = $attributes[LangfuseAttributes::TRACE_TAGS] ?? [];

        return new self(
            id: self::text($rendered['spanId'] ?? ''),
            traceId: self::text($rendered['traceId'] ?? ''),
            parentId: isset($rendered['parentSpanId']) ? self::text($rendered['parentSpanId']) : null,
            name: self::text($rendered['name'] ?? ''),
            type: ObservationType::tryFrom($string(LangfuseAttributes::OBSERVATION_TYPE) ?? '') ?? ObservationType::Span,
            level: ObservationLevel::tryFrom($level ?? '') ?? ObservationLevel::Default,
            statusMessage: $string(LangfuseAttributes::OBSERVATION_STATUS_MESSAGE),
            input: ReadBack::content($string(LangfuseAttributes::OBSERVATION_INPUT)),
            output: ReadBack::content($string(LangfuseAttributes::OBSERVATION_OUTPUT)),
            metadata: ReadBack::metadata($observationMetadata, $traceMetadata),
            model: $string(LangfuseAttributes::OBSERVATION_MODEL_NAME),
            modelParameters: ReadBack::modelParameters($json(LangfuseAttributes::OBSERVATION_MODEL_PARAMETERS)),
            usageDetails: ReadBack::usage($json(LangfuseAttributes::OBSERVATION_USAGE_DETAILS)),
            promptName: $string(LangfuseAttributes::OBSERVATION_PROMPT_NAME),
            promptVersion: is_int($promptVersion) ? $promptVersion : null,
            userId: $string(LangfuseAttributes::USER_ID),
            sessionId: $string(LangfuseAttributes::SESSION_ID),
            tags: is_array($tags) ? array_values(array_filter($tags, is_string(...))) : [],
            version: $string(LangfuseAttributes::VERSION),
            // Langfuse files an observation without one under its own "default".
            environment: $string(LangfuseAttributes::ENVIRONMENT) ?? 'default',
            release: $string(LangfuseAttributes::RELEASE),
            // Langfuse names a trace's root after itself when no trace name was given.
            // An explicitly placed observation (`as_root`) is its trace's root despite its parent.
            traceName: $string(LangfuseAttributes::TRACE_NAME) ?? (isset($rendered['parentSpanId']) && ($attributes[LangfuseAttributes::AS_ROOT] ?? false) !== true
                ? null
                : self::text($rendered['name'] ?? '')),
            public: ($attributes[LangfuseAttributes::TRACE_PUBLIC] ?? false) === true,
            startTime: self::time(self::text($rendered['startTimeUnixNano'] ?? '0')),
            endTime: self::time(self::text($rendered['endTimeUnixNano'] ?? '0')),
            completionStartTime: is_string($completionStart) ? CarbonImmutable::parse($completionStart, 'UTC') : null,
        );
    }

    public function isRoot(): bool
    {
        return $this->parentId === null;
    }

    /**
     * Whether anything a prompt or completion could leak through reached Langfuse here.
     */
    public function hasContent(): bool
    {
        if ($this->input !== null || $this->output !== null) {
            return true;
        }

        return self::hasMessagesKey($this->metadata);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function hasMessagesKey(array $values): bool
    {
        foreach ($values as $key => $value) {
            // Metadata keys are dotted paths, so `request.messages` is a messages key too.
            if (in_array('messages', explode('.', (string) $key), true) || (is_array($value) && self::hasMessagesKey($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'traceId' => $this->traceId,
            'parentId' => $this->parentId,
            'name' => $this->name,
            'type' => $this->type->value,
            'level' => $this->level->value,
            'statusMessage' => $this->statusMessage,
            'input' => $this->input,
            'output' => $this->output,
            'metadata' => $this->metadata,
            'model' => $this->model,
            'modelParameters' => $this->modelParameters,
            'usageDetails' => $this->usageDetails,
            'promptName' => $this->promptName,
            'promptVersion' => $this->promptVersion,
            'userId' => $this->userId,
            'sessionId' => $this->sessionId,
            'tags' => $this->tags,
            'version' => $this->version,
            'environment' => $this->environment,
            'release' => $this->release,
            'traceName' => $this->traceName,
            'public' => $this->public,
            'startTime' => $this->startTime->format('Y-m-d\TH:i:s.uP'),
            'endTime' => $this->endTime->format('Y-m-d\TH:i:s.uP'),
            'completionStartTime' => $this->completionStartTime?->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function attributes(mixed $encoded): array
    {
        $attributes = [];

        foreach (is_array($encoded) ? $encoded : [] as $attribute) {
            if (! is_array($attribute) || ! is_string($attribute['key'] ?? null) || ! is_array($attribute['value'] ?? null)) {
                continue;
            }

            $value = $attribute['value'];
            $array = is_array($value['arrayValue'] ?? null) ? $value['arrayValue']['values'] ?? null : null;

            $attributes[$attribute['key']] = match (true) {
                is_array($array) => array_column($array, 'stringValue'),
                isset($value['intValue']) && is_numeric($value['intValue']) => (int) $value['intValue'],
                default => reset($value),
            };
        }

        return $attributes;
    }

    private static function time(string $nanoseconds): CarbonImmutable
    {
        $padded = str_pad($nanoseconds, 10, '0', STR_PAD_LEFT);

        return CarbonImmutable::createFromFormat('U.u', substr($padded, 0, -9) . '.' . substr($padded, -9, 6), 'UTC')
            ?: CarbonImmutable::createFromTimestampUTC(0);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
