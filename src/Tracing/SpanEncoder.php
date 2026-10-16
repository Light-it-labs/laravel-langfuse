<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Otel\LangfuseAttributes;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelStatusCode;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Support\EventSerializer;

/**
 * Renders an ended observation as the OTLP span the Python SDK v5 would send for it.
 */
final readonly class SpanEncoder
{
    /**
     * OpenTelemetry's default `max_span_attributes`, which the Python SDK keeps.
     */
    public const int MAX_ATTRIBUTES = 128;

    /**
     * Keys the Python SDK keeps a slot for, ahead of metadata, while they may still be written.
     */
    private const array RESERVED_KEYS = [
        LangfuseAttributes::OBSERVATION_TYPE,
        LangfuseAttributes::OBSERVATION_LEVEL,
        LangfuseAttributes::OBSERVATION_STATUS_MESSAGE,
        LangfuseAttributes::VERSION,
        LangfuseAttributes::ENVIRONMENT,
        LangfuseAttributes::OBSERVATION_INPUT,
        LangfuseAttributes::OBSERVATION_OUTPUT,
    ];

    private const array RESERVED_GENERATION_KEYS = [
        LangfuseAttributes::OBSERVATION_MODEL_NAME,
        LangfuseAttributes::OBSERVATION_USAGE_DETAILS,
        LangfuseAttributes::OBSERVATION_COST_DETAILS,
        LangfuseAttributes::OBSERVATION_COMPLETION_START_TIME,
        LangfuseAttributes::OBSERVATION_MODEL_PARAMETERS,
        LangfuseAttributes::OBSERVATION_PROMPT_NAME,
        LangfuseAttributes::OBSERVATION_PROMPT_VERSION,
    ];

    public function __construct(
        private string|null $environment,
        private string|null $release,
    ) {
    }

    public function encode(Observation $observation): OtelSpan
    {
        $propagated = $observation->propagated;
        $failed = $observation->level === ObservationLevel::Error;

        $attributes = [
            LangfuseAttributes::OBSERVATION_TYPE => $observation->type->value,
            LangfuseAttributes::OBSERVATION_LEVEL => $observation->levelSet || $observation->level !== ObservationLevel::Default
                ? $observation->level->value
                : null,
            LangfuseAttributes::OBSERVATION_STATUS_MESSAGE => $observation->statusMessage,
            LangfuseAttributes::OBSERVATION_INPUT => self::content($observation->input),
            LangfuseAttributes::OBSERVATION_OUTPUT => self::content($observation->output),
            LangfuseAttributes::VERSION => $observation->version ?? $propagated->version,
            LangfuseAttributes::ENVIRONMENT => $propagated->environment ?? $this->environment,
            LangfuseAttributes::RELEASE => $this->release,
            LangfuseAttributes::USER_ID => $propagated->userId,
            LangfuseAttributes::SESSION_ID => $propagated->sessionId,
            LangfuseAttributes::TRACE_NAME => $propagated->traceName,
            LangfuseAttributes::TRACE_TAGS => $propagated->tags === [] ? null : $propagated->tags,
            LangfuseAttributes::TRACE_PUBLIC => $observation->tracePublic ? true : null,
            // A continued queued job has a parent id, so like Python's baggage claim it gets neither.
            LangfuseAttributes::IS_APP_ROOT => $observation->parentId === null || $observation->asRoot ? true : null,
            LangfuseAttributes::AS_ROOT => $observation->asRoot ? true : null,
        ];

        $trace = [];

        foreach ($propagated->metadata as $key => $value) {
            $trace[LangfuseAttributes::TRACE_METADATA_PREFIX . $key] = EventSerializer::encode($value);
        }

        $generation = [];

        if ($observation->type->isGenerationLike()) {
            $generation = [
                LangfuseAttributes::OBSERVATION_MODEL_NAME => $observation->model,
                LangfuseAttributes::OBSERVATION_MODEL_PARAMETERS => $observation->modelParameters === null
                    ? null
                    : EventSerializer::encode($observation->modelParameters),
                // A kvlistValue reaches Langfuse as a raw dump of the AnyValue wrapper, so the map
                // travels pre-serialized, as the Python SDK sends it.
                LangfuseAttributes::OBSERVATION_USAGE_DETAILS => $observation->usageDetails === null
                    ? null
                    : EventSerializer::encode($observation->usageDetails),
                LangfuseAttributes::OBSERVATION_COST_DETAILS => $observation->costDetails === null
                    ? null
                    : EventSerializer::encode(self::costs($observation->costDetails)),
                LangfuseAttributes::OBSERVATION_COMPLETION_START_TIME => $observation->completionStartTime === null
                    ? null
                    : EventSerializer::encode($observation->completionStartTime->toIso8601()),
                LangfuseAttributes::OBSERVATION_PROMPT_NAME => $observation->promptName,
                LangfuseAttributes::OBSERVATION_PROMPT_VERSION => $observation->promptVersion,
            ];
        }

        $attributes = array_filter($attributes, static fn (mixed $value): bool => $value !== null);
        $generation = array_filter($generation, static fn (mixed $value): bool => $value !== null);
        $attributes = [
            ...$attributes,
            ...$this->metadata($observation, [...$attributes, ...$trace, ...$generation]),
            ...$trace,
            ...$generation,
        ];

        return new OtelSpan(
            traceId: $observation->traceId,
            spanId: $observation->id,
            parentSpanId: $observation->parentId,
            name: EventSerializer::scrub($observation->name),
            startTimeUnixNano: $observation->startTime->toNanoString(),
            endTimeUnixNano: ($observation->endTime ?? OtelTimestamp::now())->toNanoString(),
            attributes: array_map(self::scrubbed(...), $attributes),
            statusCode: $failed ? OtelStatusCode::Error : OtelStatusCode::Unset,
            statusMessage: $failed && $observation->statusMessage !== null
                ? EventSerializer::scrub($observation->statusMessage)
                : null,
        );
    }

    /**
     * The observation's metadata, trimmed from the newest key so the span stays within the attribute
     * limit with a slot left for every core key not written, as the Python SDK trims it.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, string>
     */
    private function metadata(Observation $observation, array $attributes): array
    {
        $metadata = [];

        foreach ($observation->metadata as $key => $value) {
            $metadata[$key === Masker::WHOLE_METADATA
                ? LangfuseAttributes::OBSERVATION_METADATA
                : LangfuseAttributes::OBSERVATION_METADATA_PREFIX . $key] = EventSerializer::encode($value);
        }

        $reserved = $observation->type->isGenerationLike()
            ? [...self::RESERVED_KEYS, ...self::RESERVED_GENERATION_KEYS]
            : self::RESERVED_KEYS;
        $free = max(0, self::MAX_ATTRIBUTES - count($attributes) - count(array_diff($reserved, array_keys($attributes))));

        if (count($metadata) <= $free) {
            return $metadata;
        }

        $dropped = array_slice(array_keys($metadata), $free);

        Log::warning(sprintf(
            "Dropped %d metadata key(s) from observation '%s' to stay within the span attribute limit of %d. Dropped keys include: %s",
            count($dropped),
            EventSerializer::scrub($observation->name),
            self::MAX_ATTRIBUTES,
            EventSerializer::scrub(implode(', ', array_map(
                static fn (string $key): string => str_replace(LangfuseAttributes::OBSERVATION_METADATA_PREFIX, '', $key),
                array_slice($dropped, 0, 5),
            ))),
        ));

        return array_slice($metadata, 0, $free, true);
    }

    /**
     * A string goes as written so prose reads as prose in the UI; anything else is JSON, which
     * Langfuse parses back into structure. A string that isn't UTF-8 is bytes to Python.
     */
    private static function content(mixed $value): string|null
    {
        return match (true) {
            $value === null => null,
            is_string($value) && mb_check_encoding($value, 'UTF-8') => $value,
            default => EventSerializer::encode($value),
        };
    }

    /**
     * The Python SDK sends a known zero cost as the integer `0`.
     *
     * @param array<string, int|float> $costs
     *
     * @return array<string, int|float>
     */
    private static function costs(array $costs): array
    {
        return array_map(static fn (int|float $cost): int|float => $cost === 0.0 ? 0 : $cost, $costs);
    }

    /**
     * @param string|int|float|bool|list<string> $value
     *
     * @return string|int|float|bool|list<string>
     */
    private static function scrubbed(string|int|float|bool|array $value): string|int|float|bool|array
    {
        return match (true) {
            is_string($value) => EventSerializer::scrub($value),
            is_array($value) => array_map(EventSerializer::scrub(...), $value),
            default => $value,
        };
    }
}
