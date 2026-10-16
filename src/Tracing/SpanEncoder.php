<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Lightit\Langfuse\Otel\LangfuseAttributes;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelStatusCode;
use Lightit\Langfuse\Otel\OtelTimestamp;

/**
 * Renders an ended observation as the OTLP span the Python SDK v5 would send for it.
 */
final readonly class SpanEncoder
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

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
            LangfuseAttributes::OBSERVATION_LEVEL => $observation->level === ObservationLevel::Default
                ? null
                : $observation->level->value,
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
        ];

        foreach ($observation->metadata as $key => $value) {
            $attributes[LangfuseAttributes::OBSERVATION_METADATA_PREFIX . $key] = self::json($value);
        }

        foreach ($propagated->metadata as $key => $value) {
            $attributes[LangfuseAttributes::TRACE_METADATA_PREFIX . $key] = self::json($value);
        }

        if ($observation->type->isGenerationLike()) {
            $attributes = [...$attributes, ...[
                LangfuseAttributes::OBSERVATION_MODEL_NAME => $observation->model,
                LangfuseAttributes::OBSERVATION_MODEL_PARAMETERS => $observation->modelParameters === null
                    ? null
                    : self::json($observation->modelParameters),
                // A kvlistValue reaches Langfuse as a raw dump of the AnyValue wrapper, so the map
                // travels pre-serialized, as the Python SDK sends it.
                LangfuseAttributes::OBSERVATION_USAGE_DETAILS => $observation->usageDetails === null
                    ? null
                    : self::json($observation->usageDetails),
                LangfuseAttributes::OBSERVATION_COST_DETAILS => $observation->costDetails === null
                    ? null
                    : self::json($observation->costDetails),
                LangfuseAttributes::OBSERVATION_COMPLETION_START_TIME => $observation->completionStartTime === null
                    ? null
                    : self::json($observation->completionStartTime->toIso8601()),
                LangfuseAttributes::OBSERVATION_PROMPT_NAME => $observation->promptName,
                LangfuseAttributes::OBSERVATION_PROMPT_VERSION => $observation->promptVersion,
            ]];
        }

        return new OtelSpan(
            traceId: $observation->traceId,
            spanId: $observation->id,
            parentSpanId: $observation->parentId,
            name: $observation->name,
            startTimeUnixNano: $observation->startTime->toNanoString(),
            endTimeUnixNano: ($observation->endTime ?? OtelTimestamp::now())->toNanoString(),
            attributes: array_filter($attributes, static fn (mixed $value): bool => $value !== null),
            statusCode: $failed ? OtelStatusCode::Error : OtelStatusCode::Unset,
            statusMessage: $failed ? $observation->statusMessage : null,
        );
    }

    /**
     * A string goes as written so prose reads as prose in the UI; anything else is JSON, which
     * Langfuse parses back into structure.
     */
    private static function content(mixed $value): string|null
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            default => self::json($value),
        };
    }

    private static function json(mixed $value): string
    {
        $encoded = json_encode($value, self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? 'null' : $encoded;
    }
}
