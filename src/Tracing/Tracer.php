<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\ScoreExporter;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Prompts\LinkablePrompt;
use Lightit\Langfuse\Scores\ScoreDataType;
use Lightit\Langfuse\Support\EventSerializer;
use Lightit\Langfuse\Support\Settings;
use stdClass;
use Throwable;

/**
 * The core of the package, standing in for the Python SDK's client plus OpenTelemetry's context.
 * PHP has no context propagation, so the tracer keeps it explicitly:
 *
 * - a stack of active observations: a new observation nests under the top one, and with an empty
 *   stack it starts its own trace, which is how the Python SDK behaves with and without an active
 *   span;
 * - the propagated trace attributes in force, stamped on every observation started under them;
 * - every open observation, so the end of a request can deal with work that never finished;
 * - a buffer of ended observations, rendered as spans, waiting for `flush()`;
 * - a buffer of scores, which the Python SDK hands to its score consumer thread.
 *
 * It is scoped, so each HTTP request, queue job and Octane request starts clean. Every entry point
 * is self-guarding: tracing must never fail or alter the work it describes.
 */
final class Tracer
{
    /**
     * OpenTelemetry's default `max_queue_size`, which the Python SDK keeps.
     */
    public const int MAX_QUEUE_SIZE = 2048;

    /**
     * The Python SDK's score queue size.
     */
    public const int MAX_SCORE_QUEUE_SIZE = 100_000;

    /** @var list<Observation> */
    private array $stack = [];

    /** @var array<string, Observation> */
    private array $open = [];

    /** @var list<OtelSpan> */
    private array $buffer = [];

    /** @var list<array<string, mixed>> */
    private array $scores = [];

    private PropagatedAttributes $propagation;

    /** @var array<string, Observation> */
    private array $reserved = [];

    /** @var array<string, Observation> */
    private array $streamBound = [];

    private RemoteParent|null $remoteParent = null;

    private float $lastExportAt;

    private bool $warnedFull = false;

    /**
     * The Python SDK reports its configuration once, when its client starts; a PHP process stands
     * in for that start, so a worker or an Octane server reports once and FPM once per request.
     */
    private static bool $reportedConfiguration = false;

    public function __construct(
        private readonly Exporter $exporter,
        private readonly Masker $masker,
        private readonly ScoreExporter|null $scoreExporter = null,
    ) {
        $this->propagation = PropagatedAttributes::none();
        $this->lastExportAt = self::clock();
        self::reportConfiguration();
    }

    /**
     * Python's client start-up messages, word for word: tracing switched off is info, a missing key
     * is a warning, and either leaves the client disabled.
     */
    private static function reportConfiguration(): void
    {
        if (self::$reportedConfiguration) {
            return;
        }

        self::$reportedConfiguration = true;

        try {
            if (! Settings::flag('langfuse.tracing_enabled', true)) {
                Log::info('Configuration: Langfuse tracing is explicitly disabled. No data will be sent to the Langfuse API.');
            }

            foreach (['public_key' => 'LANGFUSE_PUBLIC_KEY', 'secret_key' => 'LANGFUSE_SECRET_KEY'] as $key => $variable) {
                if (Settings::text("langfuse.{$key}") === '') {
                    Log::warning("Authentication error: Langfuse client initialized without {$key}. Client will be disabled. Provide a {$key} parameter or set {$variable} environment variable. ");

                    return;
                }
            }
        } catch (Throwable) {
            // Reporting must never break the app.
        }
    }

    /**
     * @internal Lets tests see the start-up messages again.
     */
    public static function forgetReportedConfiguration(): void
    {
        self::$reportedConfiguration = false;
    }

    /**
     * Python parity: tracing is on unless switched off, and off whenever a key is missing, because
     * nothing could be accepted without them.
     */
    public function isEnabled(): bool
    {
        return Settings::flag('langfuse.tracing_enabled', true)
            && Settings::text('langfuse.public_key') !== ''
            && Settings::text('langfuse.secret_key') !== '';
    }

    /**
     * Whether automatically captured content (agent messages, a wrapper's return value) is recorded.
     * Off by default because prompts can carry PHI; values a developer passes explicitly are always
     * recorded, as in the Python SDK.
     */
    public function capturesContent(): bool
    {
        return Settings::flag('langfuse.capture_content', false);
    }

    /**
     * Starts an observation. Its parent is, in order: the explicit `traceId`/`parentObservationId`
     * (joining a trace started elsewhere), the given parent, or the current observation. With none
     * of them it opens a new trace. The observation doesn't become current; see `activate()`.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     */
    public function startObservation(
        string $name,
        ObservationType $as = ObservationType::Span,
        Observation|null $parent = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
        mixed $input = null,
        array|null $metadata = null,
        string|null $version = null,
        string|null $model = null,
        array|null $modelParameters = null,
        string|null $promptName = null,
        int|null $promptVersion = null,
        OtelTimestamp|null $startTime = null,
        mixed $output = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
    ): Observation {
        try {
            $explicit = $traceId !== null && OtelIds::isTraceId($traceId);
            [$traceId, $parentId] = $this->placement($parent, $traceId, $parentObservationId);
            $recording = $this->isEnabled() && $this->keeps($traceId);

            $observation = new Observation(
                tracer: $this,
                id: OtelIds::spanId(),
                traceId: $traceId,
                parentId: $parentId,
                name: $name,
                type: $as,
                recording: $recording,
                startTime: $startTime ?? OtelTimestamp::now(),
                propagated: $this->inheritedPropagation($parent, $traceId, $parentId),
                asRoot: $explicit,
            );

            if ($observation->recording) {
                $this->open[$observation->id] = $observation;

                $observation->update(
                    input: $input,
                    metadata: $metadata,
                    version: $version,
                    model: $model,
                    modelParameters: $modelParameters,
                    promptName: $promptName,
                    promptVersion: $promptVersion,
                    output: $output,
                    level: $level,
                    statusMessage: $statusMessage,
                    completionStartTime: $completionStartTime,
                    usageDetails: $usageDetails,
                    costDetails: $costDetails,
                    prompt: $prompt,
                );
            }

            return $observation;
        } catch (Throwable $exception) {
            $this->report($exception);

            return $this->detached($name, $as);
        }
    }

    /**
     * An `event`: a point in time rather than a span, so it starts and ends at once.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function event(
        string $name,
        mixed $input = null,
        mixed $output = null,
        array|null $metadata = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        string|null $version = null,
        Observation|null $parent = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
    ): Observation {
        $event = $this->startObservation(
            $name,
            ObservationType::Event,
            parent: $parent,
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata,
            version: $version,
            output: $output,
            level: $level,
            statusMessage: $statusMessage,
        );
        $event->end($event->startTime);

        return $event;
    }

    public function current(): Observation|null
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }

    /**
     * Null when tracing is off, as Python's no-op client has no ids to give; a sampled-out trace
     * still has real ones.
     */
    public function currentTraceId(): string|null
    {
        return $this->isEnabled() ? $this->current()?->traceId : null;
    }

    public function currentObservationId(): string|null
    {
        return $this->isEnabled() ? $this->current()?->id : null;
    }

    /**
     * Makes the observation current, so observations started from here on nest under it.
     */
    public function activate(Observation $observation): void
    {
        $this->stack[] = $observation;
    }

    /**
     * Stops the observation being current wherever it sits in the stack, so a caller that ends work
     * out of order can't leave a stale parent behind.
     */
    public function deactivate(Observation $observation): void
    {
        $this->stack = array_values(array_filter(
            $this->stack,
            static fn (Observation $active): bool => $active !== $observation,
        ));
    }

    /**
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     *
     * @return TReturn
     */
    public function withActive(Observation $observation, Closure $callback): mixed
    {
        $this->activate($observation);

        try {
            return $callback();
        } finally {
            $this->deactivate($observation);
        }
    }

    /**
     * Resumes work handed back earlier (a generator, a streamed body) in the context it was handed
     * back in, as Python runs each step in a copied context: under the observation, with the
     * propagated attributes in force at that time.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     *
     * @return TReturn
     */
    public function resume(Observation $observation, PropagatedAttributes $propagation, Closure $callback): mixed
    {
        $previous = $this->propagation;
        $this->propagation = $propagation;

        try {
            return $this->withActive($observation, $callback);
        } finally {
            $this->propagation = $previous;
        }
    }

    public function propagation(): PropagatedAttributes
    {
        return $this->propagation;
    }

    /**
     * The Python SDK's `propagate_attributes`: stamps the attributes on the current observation and
     * on every observation started while the callback runs, refining any outer scope.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     *
     * @return TReturn
     */
    public function propagate(PropagatedAttributes $attributes, Closure $callback): mixed
    {
        $previous = $this->propagation;

        $this->current()?->propagate($attributes);
        $this->propagation = $previous->merge($attributes);

        try {
            return $callback();
        } finally {
            $this->propagation = $previous;
        }
    }

    /**
     * Ends an observation together with a stream it returned: `streamEnded()` when the stream is
     * consumed, `streamFailed()` when its run fails, which laravel/ai's `then()` never reports.
     */
    public function endWithStream(string $invocationId, Observation $observation): void
    {
        $this->streamBound[$invocationId] = $observation;
    }

    public function streamEnded(string $invocationId): void
    {
        unset($this->streamBound[$invocationId]);
    }

    public function streamFailed(string $invocationId, Throwable $exception): void
    {
        $observation = $this->streamBound[$invocationId] ?? null;
        unset($this->streamBound[$invocationId]);

        $observation?->fail($exception);
        $observation?->end();
    }

    /**
     * Holds a parent for work that will start later, outside the code that knows the parent: a
     * stream returned from a wrapper is iterated after the wrapper's closure has returned, so its
     * agent observation must still find the wrapper by the invocation id it carries.
     */
    public function reserveParent(string $key, Observation $parent): void
    {
        $this->reserved[$key] = $parent;
    }

    public function claimReservedParent(string $key): Observation|null
    {
        $parent = $this->reserved[$key] ?? null;
        unset($this->reserved[$key]);

        return $parent;
    }

    /**
     * Continues a trace from another process, as a queued job does with the trace open at dispatch:
     * while nothing is active here, new observations nest under the remote parent and take its
     * sampling verdict, and the propagated attributes are in force as the outermost scope.
     */
    public function continueTrace(RemoteParent|null $parent, PropagatedAttributes $propagation): void
    {
        $this->remoteParent = $parent;
        $this->propagation = $propagation;
    }

    public function remoteParent(): RemoteParent|null
    {
        return $this->remoteParent;
    }

    /**
     * What another process needs to continue the trace open here: the current observation, else the
     * remote parent this process continues. Null when nothing is open or tracing is off.
     */
    public function traceContext(): RemoteParent|null
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $current = $this->current();

        if ($current === null || ! OtelIds::isSpanId($current->id)) {
            return $this->remoteParent;
        }

        return new RemoteParent($current->traceId, $current->id, $current->recording);
    }

    /**
     * Observations started and not yet ended, oldest first.
     *
     * @return list<Observation>
     */
    public function openObservations(): array
    {
        return array_values($this->open);
    }

    public function bufferedCount(): int
    {
        return count($this->buffer);
    }

    /**
     * Sends every ended observation and every score buffered so far, synchronously. Open
     * observations aren't sent, as in the Python SDK; they go out once they end.
     */
    public function flush(): void
    {
        $this->flushSpans();
        $this->flushScores();
    }

    public function bufferedScoreCount(): int
    {
        return count($this->scores);
    }

    /**
     * Buffers a score for the next flush. A no-op while tracing is off or a key is missing, and
     * dropped with its trace when that is sampled out; a score without a trace, or whose trace id
     * no sampler can read, is kept. The comment and metadata are not masked, as in Python.
     *
     * @param ScoreDataType|string|null $dataType sent as given; Langfuse validates it
     */
    public function score(
        string $name,
        int|float|bool|string $value,
        string|null $sessionId = null,
        string|null $datasetRunId = null,
        string|null $traceId = null,
        string|null $observationId = null,
        string|null $scoreId = null,
        ScoreDataType|string|null $dataType = null,
        string|null $comment = null,
        string|null $configId = null,
        mixed $metadata = null,
        DateTimeInterface|null $timestamp = null,
        string|null $environment = null,
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            $score = array_filter([
                'id' => $scoreId !== null && $scoreId !== '' ? $scoreId : OtelIds::spanId(),
                'traceId' => $traceId,
                'sessionId' => $sessionId,
                'observationId' => $observationId,
                'datasetRunId' => $datasetRunId,
                'name' => $name,
                // Python's request model turned booleans and integers into floats (True -> 1.0).
                'value' => is_string($value) ? $value : (float) $value,
                'comment' => $comment,
                'environment' => $environment !== null && $environment !== '' ? $environment : Settings::environment(),
                'dataType' => $dataType instanceof ScoreDataType ? $dataType->value : $dataType,
                'configId' => $configId,
                'timestamp' => EventSerializer::dateTime($timestamp ?? Date::now()->utc()),
                'metadata' => self::scoreMetadata($metadata),
            ], static fn (mixed $field): bool => $field !== null);

            // Python force-samples a score whose trace id isn't 32 hex characters.
            $sampled = $traceId === null
                || preg_match('/^[0-9a-f]{32}$/', $traceId) !== 1
                || Sampler::keeps($traceId, $this->sampleRate());

            if ($sampled) {
                $this->enqueueScore($score);
            }
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Error creating score: Failed to process score event for trace_id=%s, name=%s. Error: %s',
                $traceId ?? 'None',
                $name,
                $exception->getMessage(),
            ));
        }
    }

    private function flushSpans(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $spans = $this->buffer;
        $this->buffer = [];
        $this->lastExportAt = self::clock();

        try {
            $this->exporter->export($spans);
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }

    private function flushScores(): void
    {
        if ($this->scores === []) {
            return;
        }

        $scores = $this->scores;
        $this->scores = [];

        try {
            $this->scoreExporter()->exportScores($scores);
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }

    /**
     * Scores wait for the end of the unit of work or an explicit flush, not the flush interval, since
     * they are often written from inside the request they describe. A buffer that reaches
     * `flush_at` drains inline, which can hold the caller for up to `langfuse.timeout`.
     *
     * @param array<string, mixed> $score
     */
    private function enqueueScore(array $score): void
    {
        if (count($this->scores) >= self::MAX_SCORE_QUEUE_SIZE) {
            Log::warning('System overload: Score queue has reached capacity (100,000 items). Score will be dropped. Consider increasing flush frequency or decreasing event volume.');

            return;
        }

        $this->scores[] = $score;

        if (count($this->scores) >= Settings::flushAt()) {
            $this->flushScores();
        }
    }

    /**
     * A tracer built by hand, without a score exporter, sends scores where its exporter does when
     * it can take them, else where the container sends them.
     */
    private function scoreExporter(): ScoreExporter
    {
        return $this->scoreExporter
            ?? ($this->exporter instanceof ScoreExporter ? $this->exporter : Container::getInstance()->make(ScoreExporter::class));
    }

    /**
     * Any value, serialized now as the Python SDK's serializer would, so a model or a closure in it
     * can't fail the export or a queued job later. An empty PHP array is sent as an empty map.
     */
    private static function scoreMetadata(mixed $metadata): mixed
    {
        if ($metadata === null) {
            return null;
        }

        if ($metadata === []) {
            return new stdClass();
        }

        return json_decode(EventSerializer::encode($metadata), flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @internal Called by `Observation::end()`.
     */
    public function ended(Observation $observation): void
    {
        unset($this->open[$observation->id]);

        $this->deactivate($observation);

        if (! $observation->recording) {
            return;
        }

        try {
            $this->enqueue($this->encoder()->encode($observation));
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }

    /**
     * The batch span processor's queue without its worker thread: an ended span waits here and is
     * drained inline once a batch is full or the schedule delay has passed, so a long job streams
     * its observations instead of holding them all until it ends.
     */
    private function enqueue(OtelSpan $span): void
    {
        if (count($this->buffer) >= self::MAX_QUEUE_SIZE) {
            array_shift($this->buffer);

            if (! $this->warnedFull) {
                $this->warnedFull = true;
                Log::warning('The Langfuse export buffer is full; dropping the oldest observations.');
            }
        }

        $this->buffer[] = $span;

        if (count($this->buffer) >= Settings::flushAt()
            || self::clock() - $this->lastExportAt > Settings::number('langfuse.flush_interval', 5, 0)) {
            $this->flushSpans();
        }
    }

    /**
     * @internal Used by `Observation` to mask content as it is written.
     */
    public function masker(): Masker
    {
        return $this->masker;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function placement(Observation|null $parent, string|null $traceId, string|null $parentObservationId): array
    {
        if ($traceId !== null) {
            if (OtelIds::isTraceId($traceId)) {
                $parentId = $parentObservationId !== null && OtelIds::isSpanId($parentObservationId)
                    ? $parentObservationId
                    : null;

                return [$traceId, $parentId];
            }

            Log::warning('Ignored an invalid Langfuse trace id; the observation starts its own trace.');
        }

        $parent ??= $this->current();

        if ($parent === null && $this->remoteParent !== null) {
            return [$this->remoteParent->traceId, $this->remoteParent->observationId];
        }

        return $parent === null ? [OtelIds::traceId(), null] : [$parent->traceId, $parent->id];
    }

    /**
     * A trace continued from another process keeps the verdict it was given there.
     */
    private function keeps(string $traceId): bool
    {
        if ($this->remoteParent?->traceId === $traceId) {
            return $this->remoteParent->sampled;
        }

        return Sampler::keeps($traceId, $this->sampleRate());
    }

    /**
     * A child inherits its parent's trace attributes as well as the scope in force, so work that
     * resumes after the scope has closed (a deferred stream, say) still carries them. While the
     * parent is active the scope in force is authoritative, as in Python, so an inner scope that has
     * closed doesn't leak into later siblings through what it stamped on the parent.
     */
    private function inheritedPropagation(Observation|null $parent, string $traceId, string|null $parentId): PropagatedAttributes
    {
        $parent ??= $this->current();

        if ($parent === null || $parent->traceId !== $traceId || $parent->id !== $parentId
            || in_array($parent, $this->stack, true)) {
            return $this->propagation;
        }

        return $parent->propagated->merge($this->propagation);
    }

    /**
     * A non-recording stand-in, so a caller holding the result never has to handle a failure.
     */
    private function detached(string $name, ObservationType $as): Observation
    {
        return new Observation(
            tracer: $this,
            id: str_repeat('0', 16),
            traceId: str_repeat('0', 32),
            parentId: null,
            name: $name,
            type: $as,
            recording: false,
            startTime: OtelTimestamp::now(),
            propagated: PropagatedAttributes::none(),
        );
    }

    private function sampleRate(): float
    {
        return Settings::number('langfuse.sample_rate', 1.0, 0.0, 1.0);
    }

    private function encoder(): SpanEncoder
    {
        return new SpanEncoder(environment: Settings::environment(), release: Settings::release());
    }

    /**
     * Seconds, read through Laravel's date factory so a test can travel past the flush interval.
     */
    private static function clock(): float
    {
        return Date::now()->getPreciseTimestamp(3) / 1000;
    }

    private function report(Throwable $exception): void
    {
        Log::warning('Langfuse tracing failed.', ['reason' => $exception->getMessage()]);
    }
}
