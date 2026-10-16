<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use Throwable;

/**
 * The public tracing API behind the `Langfuse` facade, mirroring the Python SDK v5's `@observe`,
 * `start_observation` and `propagate_attributes` with closures in place of decorators and context
 * managers. Every call resolves from the current container rather than one captured at
 * construction: the tracer is scoped to the unit of work, and under Octane this manager can be
 * built at boot (by `mask()` in a service provider, say) and then shared by every request's clone
 * of the application.
 */
final readonly class Langfuse
{

    /**
     * Python's `@observe`: runs the callback with a new observation current, so laravel/ai calls and
     * nested observations inside it become its children. Returns the callback's value; a throw marks
     * the observation ERROR and is rethrown unchanged. A returned stream keeps the observation open
     * until the stream has been consumed.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     * @param array<string, mixed> $metadata
     *
     * @return TReturn
     */
    public function observe(
        string $name,
        Closure $callback,
        ObservationType|string $as = ObservationType::Span,
        mixed $input = null,
        array $metadata = [],
        string|null $version = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
    ): mixed {
        $tracer = $this->tracer();

        $observation = $tracer->startObservation(
            name: $name,
            as: $this->type($as),
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
            version: $version,
        );

        try {
            $result = $tracer->withActive($observation, static fn (): mixed => $callback($observation));
        } catch (Throwable $exception) {
            $observation->fail($exception);
            $observation->end();

            throw $exception;
        }

        if ($result instanceof StreamableAgentResponse) {
            $this->endAfterStream($tracer, $observation, $result);

            return $result;
        }

        if ($tracer->capturesContent()) {
            $observation->update(output: $result);
        }

        $observation->end();

        return $result;
    }

    /**
     * Python's `start_observation`: an observation that doesn't become current; the caller ends it.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed>|null $modelParameters
     */
    public function startObservation(
        string $name,
        ObservationType|string $as = ObservationType::Span,
        mixed $input = null,
        array $metadata = [],
        string|null $version = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
        string|null $model = null,
        array|null $modelParameters = null,
        string|null $promptName = null,
        int|null $promptVersion = null,
    ): Observation {
        return $this->tracer()->startObservation(
            name: $name,
            as: $this->type($as),
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
            version: $version,
            model: $model,
            modelParameters: $modelParameters,
            promptName: $promptName,
            promptVersion: $promptVersion,
        );
    }

    /**
     * Python's `propagate_attributes`: stamps the attributes on the current observation and on every
     * observation started inside the callback, including queued jobs it dispatches. Nested calls
     * merge metadata and union tags; invalid values are dropped with a warning.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @param array<int, string> $tags
     * @param array<string, mixed> $metadata
     *
     * @return TReturn
     */
    public function propagateAttributes(
        Closure $callback,
        string|null $userId = null,
        string|null $sessionId = null,
        array $tags = [],
        array $metadata = [],
        string|null $version = null,
        string|null $traceName = null,
        string|null $environment = null,
    ): mixed {
        return $this->tracer()->propagate(
            PropagatedAttributes::make(
                userId: $userId,
                sessionId: $sessionId,
                tags: $tags,
                metadata: $metadata,
                version: $version,
                traceName: $traceName,
                environment: $environment,
            ),
            $callback,
        );
    }

    /**
     * Python's `update_current_span` / `update_current_generation`; a no-op with nothing current.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     */
    public function updateCurrentObservation(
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
    ): void {
        $this->tracer()->current()?->update(
            input: $input,
            output: $output,
            metadata: $metadata,
            level: $level,
            statusMessage: $statusMessage,
            version: $version,
            model: $model,
            modelParameters: $modelParameters,
            usageDetails: $usageDetails,
            completionStartTime: $completionStartTime,
            promptName: $promptName,
            promptVersion: $promptVersion,
        );
    }

    public function currentTraceId(): string|null
    {
        return $this->tracer()->currentTraceId();
    }

    public function currentObservationId(): string|null
    {
        return $this->tracer()->currentObservationId();
    }

    /**
     * Python's `create_trace_id`: random, or the first 16 bytes of the seed's SHA-256 so an external
     * id always maps to the same trace.
     */
    public function createTraceId(string|null $seed = null): string
    {
        return $seed === null ? OtelIds::traceId() : OtelIds::traceIdFromSeed($seed);
    }

    public function setCurrentTraceAsPublic(): void
    {
        $this->tracer()->current()?->setTraceAsPublic();
    }

    /**
     * Sends every ended observation buffered so far. Open ones go out once they end.
     */
    public function flush(): void
    {
        $this->tracer()->flush();
    }

    /**
     * Python's `mask`: the function every observation's input, output and metadata pass through
     * before they are recorded.
     *
     * @param Closure(mixed): mixed $mask
     */
    public function mask(Closure $mask): void
    {
        Container::getInstance()->make(Masker::class)->using($mask);
    }

    /**
     * A stream returned from the callback is consumed after it returns, so the observation ends
     * when the stream does, and the stream's agent run finds it as its parent by invocation id.
     */
    private function endAfterStream(Tracer $tracer, Observation $observation, StreamableAgentResponse $response): void
    {
        $invocationId = $response->invocationId;

        $tracer->reserveParent($invocationId, $observation);
        $tracer->endWithStream($invocationId, $observation);

        $response->then(static function (StreamedAgentResponse $streamed) use ($tracer, $observation, $invocationId): void {
            if ($tracer->capturesContent()) {
                $observation->update(output: $streamed->text);
            }

            $tracer->streamEnded($invocationId);
            $observation->end();
        });
    }

    private function type(ObservationType|string $as): ObservationType
    {
        if ($as instanceof ObservationType) {
            return $as;
        }

        $type = ObservationType::tryFrom($as);

        if ($type === null) {
            Log::warning("Unknown Langfuse observation type [{$as}]; recorded as a span.");
        }

        return $type ?? ObservationType::Span;
    }

    private function tracer(): Tracer
    {
        return Container::getInstance()->make(Tracer::class);
    }
}
