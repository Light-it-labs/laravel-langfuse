<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Lightit\Langfuse\Otel\OtelTimestamp;

/**
 * One Langfuse observation: an OpenTelemetry span with Langfuse semantics. It is recorded only when
 * tracing is on and its trace is sampled in; otherwise every write is a no-op, so callers never
 * branch on whether tracing happens.
 *
 * Content (input, output, metadata) passes through the app's mask as it is written, as in the
 * Python SDK, so unmasked data never sits in memory waiting for export.
 */
final class Observation
{
    public private(set) mixed $input = null;

    public private(set) mixed $output = null;

    /** @var array<string, mixed> */
    public private(set) array $metadata = [];

    public private(set) ObservationLevel $level = ObservationLevel::Default;

    /**
     * Whether a level was ever given, so an explicit DEFAULT is sent as the Python SDK sends it.
     */
    public private(set) bool $levelSet = false;

    public private(set) string|null $statusMessage = null;

    public private(set) string|null $version = null;

    public private(set) string|null $model = null;

    /** @var array<string, mixed>|null */
    public private(set) array|null $modelParameters = null;

    /** @var array<string, int>|null */
    public private(set) array|null $usageDetails = null;

    /**
     * Costs the caller already knows (a provider-reported cost, or zeros for a failed call, as the
     * Python SDK sends them); when set, Langfuse uses these instead of pricing the usage itself.
     *
     * @var array<string, float>|null
     */
    public private(set) array|null $costDetails = null;

    public private(set) OtelTimestamp|null $completionStartTime = null;

    public private(set) string|null $promptName = null;

    public private(set) int|null $promptVersion = null;

    public private(set) OtelTimestamp|null $endTime = null;

    /**
     * When the work already finished, for an observation held open only so more can still be
     * written to it (a session id known later, say); the end-of-work safety net ends it here.
     */
    public private(set) OtelTimestamp|null $finishedAt = null;

    public private(set) bool $tracePublic = false;

    public private(set) PropagatedAttributes $propagated;

    public function __construct(
        private readonly Tracer $tracer,
        public readonly string $id,
        public readonly string $traceId,
        public readonly string|null $parentId,
        public readonly string $name,
        public readonly ObservationType $type,
        public readonly bool $recording,
        public readonly OtelTimestamp $startTime,
        PropagatedAttributes $propagated,
        /**
         * Placed by an explicit trace id, the Python SDK's `trace_context`: the root of its trace.
         */
        public readonly bool $asRoot = false,
    ) {
        $this->propagated = $propagated;
    }

    /**
     * Sets the given fields; a null argument leaves the field as it was. Metadata merges per key and
     * a null value never erases an earlier one. Generation fields are ignored on types Langfuse
     * doesn't price.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     */
    public function update(
        mixed $input = null,
        mixed $output = null,
        array|null $metadata = null,
        ObservationLevel|null $level = null,
        string|null $statusMessage = null,
        string|null $version = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        OtelTimestamp|null $completionStartTime = null,
        string|null $promptName = null,
        int|null $promptVersion = null,
        array|null $costDetails = null,
    ): self {
        if (! $this->recording || $this->endTime !== null) {
            return $this;
        }

        $masker = $this->tracer->masker();

        if ($input !== null) {
            $this->input = $masker->apply($input);
        }

        if ($output !== null) {
            $this->output = $masker->apply($output);
        }

        if ($metadata !== null) {
            $this->metadata = [...$this->metadata, ...$masker->applyToMetadata($metadata)];
        }

        $this->level = $level ?? $this->level;
        $this->levelSet = $this->levelSet || $level !== null;
        $this->statusMessage = $statusMessage ?? $this->statusMessage;
        $this->version = $version ?? $this->version;

        if ($this->type->isGenerationLike()) {
            $this->model = $model ?? $this->model;
            $this->modelParameters = $modelParameters ?? $this->modelParameters;
            $this->usageDetails = $usageDetails ?? $this->usageDetails;
            $this->costDetails = $costDetails ?? $this->costDetails;
            $this->completionStartTime = $completionStartTime ?? $this->completionStartTime;
            $this->promptName = $promptName ?? $this->promptName;
            $this->promptVersion = $promptVersion ?? $this->promptVersion;
        }

        return $this;
    }

    /**
     * Marks this observation with an ERROR level and the exception's message, as the Python SDK
     * does when a wrapped call or an integration fails.
     */
    public function fail(\Throwable|string $error): self
    {
        return $this->update(
            level: ObservationLevel::Error,
            statusMessage: is_string($error) ? $error : $error->getMessage(),
        );
    }

    /**
     * Refines the trace-level attributes stamped on this observation, as entering
     * `propagate_attributes` does to the span that is current at that moment.
     */
    public function propagate(PropagatedAttributes $attributes): self
    {
        if ($this->recording && $this->endTime === null) {
            $this->propagated = $this->propagated->merge($attributes);
        }

        return $this;
    }

    public function setTraceAsPublic(): self
    {
        if ($this->recording && $this->endTime === null) {
            $this->tracePublic = true;
        }

        return $this;
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function startObservation(
        string $name,
        ObservationType $as = ObservationType::Span,
        mixed $input = null,
        array|null $metadata = null,
        string|null $version = null,
    ): self {
        return $this->tracer->startObservation(
            name: $name,
            as: $as,
            parent: $this,
            input: $input,
            metadata: $metadata,
            version: $version,
        );
    }

    /**
     * Ends the observation and hands it to the export buffer. Ending twice is a no-op.
     */
    public function end(OtelTimestamp|null $at = null): void
    {
        if ($this->endTime !== null) {
            return;
        }

        $at ??= OtelTimestamp::now();

        // The tracer may have moved the start up to 1 ms ahead to keep siblings in order, so a
        // faster observation could otherwise end before it began.
        $this->endTime = $at->isBefore($this->startTime) ? $this->startTime : $at;
        $this->tracer->ended($this);
    }

    /**
     * Records that the work finished at the given time while keeping the observation open, so it
     * can still be updated and is ended at that time later.
     */
    public function finishedAt(OtelTimestamp $at): self
    {
        $this->finishedAt = $at;

        return $this;
    }

    public function isEnded(): bool
    {
        return $this->endTime !== null;
    }
}
