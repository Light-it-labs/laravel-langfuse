<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Closure;
use DateTimeInterface;
use Generator;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Prompts\LinkablePrompt;
use Lightit\Langfuse\Scores\ScoreDataType;
use Lightit\Langfuse\Support\Settings;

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

    /**
     * Whether the prompt link was given for this observation, which beats a propagated one.
     */
    private bool $explicitPrompt = false;

    public function __construct(
        private readonly Tracer $tracer,
        public readonly string $id,
        public readonly string $traceId,
        public readonly string|null $parentId,
        public private(set) string $name,
        public private(set) ObservationType $type,
        public readonly bool $recording,
        public readonly OtelTimestamp $startTime,
        PropagatedAttributes $propagated,
        /**
         * Placed by an explicit trace id, the Python SDK's `trace_context`: the root of its trace.
         */
        public readonly bool $asRoot = false,
    ) {
        $this->propagated = $propagated;
        $this->linkPropagatedPrompt();
    }

    /**
     * Sets the given fields; a null argument leaves the field as it was. Metadata merges per key and
     * a null value, even one the mask returns, never erases an earlier one. A non-empty name renames
     * the observation. Generation fields are ignored on types Langfuse doesn't price, and a fallback
     * prompt is never linked.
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
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        string|null $version = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $promptName = null,
        int|null $promptVersion = null,
        array|null $costDetails = null,
        string|null $name = null,
        LinkablePrompt|null $prompt = null,
    ): self {
        if (! $this->recording || $this->endTime !== null) {
            return $this;
        }

        $masker = $this->tracer->masker();

        if ($name !== null && $name !== '') {
            $this->name = $name;
        }

        if ($input !== null) {
            $this->input = $masker->apply($input);
        }

        if ($output !== null) {
            $this->output = $masker->apply($output);
        }

        if ($metadata !== null) {
            $this->metadata = [...$this->metadata, ...$masker->applyToMetadata($metadata)];
        }

        $level = ObservationOptions::level($level);
        $this->level = $level ?? $this->level;
        $this->levelSet = $this->levelSet || $level !== null;
        $this->statusMessage = $statusMessage ?? $this->statusMessage;
        $this->version = $version ?? $this->version;

        if ($this->type->isGenerationLike()) {
            $this->model = $model ?? $this->model;
            $this->modelParameters = $modelParameters ?? $this->modelParameters;
            $this->usageDetails = $usageDetails ?? $this->usageDetails;
            $this->costDetails = $costDetails ?? $this->costDetails;
            $this->completionStartTime = ObservationOptions::timestamp($completionStartTime) ?? $this->completionStartTime;

            if ($prompt !== null && ! $prompt->isFallback()) {
                [$promptName, $promptVersion] = [$prompt->name(), $prompt->version()];
            }

            if ($promptName !== null || $promptVersion !== null) {
                $this->explicitPrompt = true;
                $this->promptName = $promptName ?? $this->promptName;
                $this->promptVersion = $promptVersion ?? $this->promptVersion;
            }
        }

        return $this;
    }

    /**
     * Marks this observation with an ERROR level and the exception's message, as the Python SDK
     * does when a wrapped call or an integration fails. An exception without a message records its
     * class name instead, as Python's `str(e) or type(e).__name__`.
     */
    public function fail(\Throwable|string $error): self
    {
        if (is_string($error)) {
            return $this->update(level: ObservationLevel::Error, statusMessage: $error);
        }

        $message = $error->getMessage();

        return $this->update(
            level: ObservationLevel::Error,
            statusMessage: $message !== '' ? $message : (new \ReflectionClass($error))->getShortName(),
        );
    }

    /**
     * @internal Python's `update_current_generation` wraps whatever is current as a generation,
     * which re-stamps its type.
     */
    public function retypeAsGeneration(): self
    {
        if ($this->recording && $this->endTime === null && $this->type !== ObservationType::Generation) {
            $this->type = ObservationType::Generation;
            $this->linkPropagatedPrompt();
        }

        return $this;
    }

    /**
     * Refines the trace-level attributes stamped on this observation, as entering
     * `propagate_attributes` does to the span that is current at that moment.
     */
    public function propagate(PropagatedAttributes $attributes): self
    {
        if ($this->recording && $this->endTime === null) {
            $this->propagated = $this->propagated->merge($attributes);

            // Python writes a propagated prompt onto the current span on entry, over its own.
            if ($attributes->promptName !== null) {
                $this->explicitPrompt = false;
            }

            $this->linkPropagatedPrompt();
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
     * Python's `start_observation` on an observation: a child of this one that doesn't become
     * current; the caller ends it. An event comes back already ended, as it is a point in time.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     */
    public function startObservation(
        string $name,
        ObservationType|string $as = ObservationType::Span,
        mixed $input = null,
        array|null $metadata = null,
        string|null $version = null,
        mixed $output = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
    ): self {
        $type = ObservationOptions::type($as);

        if ($type === ObservationType::Event) {
            return $this->createEvent($name, $input, $output, $metadata, $version, $level, $statusMessage);
        }

        return $this->tracer->startObservation(
            name: $name,
            as: $type,
            parent: $this,
            input: $input,
            metadata: $metadata,
            version: $version,
            model: $model,
            modelParameters: $modelParameters,
            output: $output,
            level: $level,
            statusMessage: $statusMessage,
            completionStartTime: $completionStartTime,
            usageDetails: $usageDetails,
            costDetails: $costDetails,
            prompt: $prompt,
        );
    }

    /**
     * Python's `start_as_current_observation` on an observation: runs the callback with a child of
     * this one current, ending it afterwards unless `endOnExit` is false.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     *
     * @return TReturn
     */
    public function startAsCurrentObservation(
        string $name,
        Closure $callback,
        ObservationType|string $as = ObservationType::Span,
        mixed $input = null,
        array|null $metadata = null,
        string|null $version = null,
        mixed $output = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
        bool $endOnExit = true,
    ): mixed {
        $child = $this->tracer->startObservation(
            name: $name,
            as: ObservationOptions::type($as, allowEvent: false),
            parent: $this,
            input: $input,
            metadata: $metadata,
            version: $version,
            model: $model,
            modelParameters: $modelParameters,
            output: $output,
            level: $level,
            statusMessage: $statusMessage,
            completionStartTime: $completionStartTime,
            usageDetails: $usageDetails,
            costDetails: $costDetails,
            prompt: $prompt,
        );

        return ObservedCall::asCurrent($this->tracer, $child, $callback, $endOnExit);
    }

    /**
     * Python's `@observe` for a child of this observation: as the facade's `observe`, nested here
     * whatever is current.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     *
     * @return (TReturn is Generator ? Generator<mixed, mixed, mixed, mixed> : TReturn)
     */
    public function observe(
        string $name,
        Closure $callback,
        ObservationType|string $as = ObservationType::Span,
        mixed $input = null,
        array|null $metadata = null,
        string|null $version = null,
        mixed $output = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
        bool|null $captureOutput = null,
    ): mixed {
        $child = $this->tracer->startObservation(
            name: $name,
            as: ObservationOptions::type($as, allowEvent: false),
            parent: $this,
            input: $input,
            metadata: $metadata,
            version: $version,
            model: $model,
            modelParameters: $modelParameters,
            output: $output,
            level: $level,
            statusMessage: $statusMessage,
            completionStartTime: $completionStartTime,
            usageDetails: $usageDetails,
            costDetails: $costDetails,
            prompt: $prompt,
        );

        return ObservedCall::observe($this->tracer, $child, $callback, $captureOutput);
    }

    /**
     * Python's `create_event` on an observation: a child of this one that starts and ends at once.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function createEvent(
        string $name,
        mixed $input = null,
        mixed $output = null,
        array|null $metadata = null,
        string|null $version = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
    ): self {
        return $this->tracer->event(
            name: $name,
            input: $input,
            output: $output,
            metadata: $metadata,
            level: $level,
            statusMessage: $statusMessage,
            version: $version,
            parent: $this,
        );
    }

    /**
     * Python's `span.score`: scores this observation, in its trace and its environment (a
     * propagated one, else `langfuse.environment`). Works before and after the observation ends.
     *
     * @param mixed $metadata any value; sent as given, without the mask
     */
    public function score(
        string $name,
        int|float|bool|string $value,
        string|null $scoreId = null,
        ScoreDataType|string|null $dataType = null,
        string|null $comment = null,
        string|null $configId = null,
        DateTimeInterface|null $timestamp = null,
        mixed $metadata = null,
    ): void {
        $this->createScore($name, $value, $this->id, $scoreId, $dataType, $comment, $configId, $timestamp, $metadata);
    }

    /**
     * Python's `span.score_trace`: scores the whole trace this observation belongs to, in the
     * observation's environment.
     *
     * @param mixed $metadata any value; sent as given, without the mask
     */
    public function scoreTrace(
        string $name,
        int|float|bool|string $value,
        string|null $scoreId = null,
        ScoreDataType|string|null $dataType = null,
        string|null $comment = null,
        string|null $configId = null,
        DateTimeInterface|null $timestamp = null,
        mixed $metadata = null,
    ): void {
        $this->createScore($name, $value, null, $scoreId, $dataType, $comment, $configId, $timestamp, $metadata);
    }

    /**
     * Python resolves a span's environment when it starts: the propagated one, else the client's.
     */
    public function environment(): string|null
    {
        return $this->propagated->environment ?? Settings::environment();
    }

    private function createScore(
        string $name,
        int|float|bool|string $value,
        string|null $observationId,
        string|null $scoreId,
        ScoreDataType|string|null $dataType,
        string|null $comment,
        string|null $configId,
        DateTimeInterface|null $timestamp,
        mixed $metadata,
    ): void {
        // The stand-in for an observation that failed to start has no trace to score.
        if (! OtelIds::isTraceId($this->traceId)) {
            return;
        }

        $this->tracer->score(
            name: $name,
            value: $value,
            traceId: $this->traceId,
            observationId: $observationId,
            scoreId: $scoreId,
            dataType: $dataType,
            comment: $comment,
            configId: $configId,
            metadata: $metadata,
            timestamp: $timestamp,
            environment: $this->environment(),
        );
    }

    /**
     * Ends the observation and hands it to the export buffer. Ending twice is a no-op.
     */
    public function end(OtelTimestamp|null $at = null): self
    {
        if ($this->endTime !== null) {
            return $this;
        }

        $this->endTime = $at ?? OtelTimestamp::now();
        $this->tracer->ended($this);

        return $this;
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

    /**
     * Python's span processor copies a propagated prompt onto each observation started in scope,
     * unless the observation was given its own.
     */
    private function linkPropagatedPrompt(): void
    {
        if ($this->explicitPrompt || ! $this->type->isGenerationLike() || $this->propagated->promptName === null) {
            return;
        }

        $this->promptName = $this->propagated->promptName;
        $this->promptVersion = $this->propagated->promptVersion;
    }
}
