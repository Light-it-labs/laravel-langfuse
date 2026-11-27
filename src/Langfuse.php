<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Prompts\ChatPrompt;
use Lightit\Langfuse\Prompts\LinkablePrompt;
use Lightit\Langfuse\Prompts\TextPrompt;
use Lightit\Langfuse\Scores\ScoreDataType;
use Lightit\Langfuse\Support\LangfuseProject;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationOptions;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\ObservedCall;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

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
     * nested observations inside it become its children. Returns the callback's value, recorded as
     * the output when content capture (or `captureOutput`) says so; a throw marks the observation
     * ERROR and is rethrown unchanged. A returned generator or stream keeps the observation open
     * until it has been consumed. An event can't be observed, so `as: 'event'` records a span.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     * @param array<string, mixed> $metadata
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
        array $metadata = [],
        string|null $version = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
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
        $tracer = $this->tracer();

        $observation = $tracer->startObservation(
            name: $name,
            as: ObservationOptions::type($as, allowEvent: false),
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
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

        return ObservedCall::observe($tracer, $observation, $callback, $captureOutput);
    }

    /**
     * Python's `start_as_current_observation`, with the block as a closure: the observation is
     * current while the callback runs and ends afterwards, unless `endOnExit` is false and the
     * caller ends it. Unlike `observe`, the return value is never recorded.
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
        mixed $output = null,
        array|null $metadata = null,
        string|null $version = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
        string|null $traceId = null,
        string|null $parentObservationId = null,
        bool $endOnExit = true,
    ): mixed {
        $tracer = $this->tracer();

        $observation = $tracer->startObservation(
            name: $name,
            as: ObservationOptions::type($as, allowEvent: false),
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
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

        return ObservedCall::asCurrent($tracer, $observation, $callback, $endOnExit);
    }

    /**
     * Python's `start_observation`: an observation that doesn't become current; the caller ends it.
     * `promptName`/`promptVersion` predate `prompt` and link the same way.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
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
        mixed $output = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
    ): Observation {
        return $this->tracer()->startObservation(
            name: $name,
            as: ObservationOptions::type($as),
            traceId: $traceId,
            parentObservationId: $parentObservationId,
            input: $input,
            metadata: $metadata === [] ? null : $metadata,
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

    /**
     * Python's `create_event`: a point-in-time observation under the current one (or the given
     * trace), started and ended at once.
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
        string|null $traceId = null,
        string|null $parentObservationId = null,
    ): Observation {
        return $this->tracer()->event(
            name: $name,
            input: $input,
            output: $output,
            metadata: $metadata,
            level: $level,
            statusMessage: $statusMessage,
            version: $version,
            traceId: $traceId,
            parentObservationId: $parentObservationId,
        );
    }

    /**
     * Python's `create_score`: a score on a trace, an observation (with its trace id), a session or
     * a dataset run. It is buffered and sent after the response or job, retried if Langfuse is
     * briefly unavailable, and never throws. Sending the same `scoreId` again updates that score.
     * Without an explicit `environment` it takes `langfuse.environment`. The comment and metadata
     * are sent as given: neither the mask nor content capture applies to them, as in Python.
     *
     * @param ScoreDataType|string|null $dataType NUMERIC and BOOLEAN take a number, the others a string
     * @param mixed $metadata any JSON-serializable value
     */
    public function createScore(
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
        $this->tracer()->score(
            name: $name,
            value: $value,
            sessionId: $sessionId,
            datasetRunId: $datasetRunId,
            traceId: $traceId,
            observationId: $observationId,
            scoreId: $scoreId,
            dataType: $dataType,
            comment: $comment,
            configId: $configId,
            metadata: $metadata,
            timestamp: $timestamp,
            environment: $environment,
        );
    }

    /**
     * Python's `score_current_span`: scores the current observation; a no-op with nothing current.
     *
     * @param mixed $metadata any JSON-serializable value
     */
    public function scoreCurrentSpan(
        string $name,
        int|float|bool|string $value,
        string|null $scoreId = null,
        ScoreDataType|string|null $dataType = null,
        string|null $comment = null,
        string|null $configId = null,
        mixed $metadata = null,
    ): void {
        $this->tracer()->current()?->score(
            name: $name,
            value: $value,
            scoreId: $scoreId,
            dataType: $dataType,
            comment: $comment,
            configId: $configId,
            metadata: $metadata,
        );
    }

    /**
     * Python's `score_current_trace`: scores the current observation's trace; a no-op with nothing
     * current.
     *
     * @param mixed $metadata any JSON-serializable value
     */
    public function scoreCurrentTrace(
        string $name,
        int|float|bool|string $value,
        string|null $scoreId = null,
        ScoreDataType|string|null $dataType = null,
        string|null $comment = null,
        string|null $configId = null,
        mixed $metadata = null,
    ): void {
        $this->tracer()->current()?->scoreTrace(
            name: $name,
            value: $value,
            scoreId: $scoreId,
            dataType: $dataType,
            comment: $comment,
            configId: $configId,
            metadata: $metadata,
        );
    }

    /**
     * Python's `propagate_attributes`: stamps the attributes on the current observation and on every
     * observation started inside the callback, including queued jobs it dispatches. Nested calls
     * merge metadata and union tags; invalid values, of any type, are dropped with a warning. A
     * prompt links the generations started inside, unless they link their own.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @param string|null $userId
     * @param string|null $sessionId
     * @param array<int, string> $tags
     * @param array<string, mixed> $metadata
     * @param string|null $version
     * @param string|null $traceName
     * @param string|null $environment
     * @param LinkablePrompt|array{name: string, version: int|string}|null $prompt
     *
     * @return TReturn
     */
    public function propagateAttributes(
        Closure $callback,
        mixed $userId = null,
        mixed $sessionId = null,
        mixed $tags = [],
        mixed $metadata = [],
        mixed $version = null,
        mixed $traceName = null,
        mixed $environment = null,
        mixed $prompt = null,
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
                prompt: $prompt,
            ),
            $callback,
        );
    }

    /**
     * Python's `update_current_span`; a no-op with nothing current. The observation keeps its type.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function updateCurrentSpan(
        string|null $name = null,
        mixed $input = null,
        mixed $output = null,
        array|null $metadata = null,
        string|null $version = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
    ): void {
        if (! $this->tracer()->isEnabled()) {
            return;
        }

        $this->tracer()->current()?->update(
            input: $input,
            output: $output,
            metadata: $metadata,
            level: $level,
            statusMessage: $statusMessage,
            version: $version,
            name: $name,
        );
    }

    /**
     * Python's `update_current_generation`; a no-op with nothing current. As in Python, the current
     * observation becomes a generation, whatever type it was started as.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     * @param array<string, float>|null $costDetails
     */
    public function updateCurrentGeneration(
        string|null $name = null,
        mixed $input = null,
        mixed $output = null,
        array|null $metadata = null,
        string|null $version = null,
        ObservationLevel|string|null $level = null,
        string|null $statusMessage = null,
        DateTimeInterface|OtelTimestamp|null $completionStartTime = null,
        string|null $model = null,
        array|null $modelParameters = null,
        array|null $usageDetails = null,
        array|null $costDetails = null,
        LinkablePrompt|null $prompt = null,
    ): void {
        if (! $this->tracer()->isEnabled()) {
            return;
        }

        $this->tracer()->current()?->retypeAsGeneration()->update(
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
            costDetails: $costDetails,
            name: $name,
            prompt: $prompt,
        );
    }

    /**
     * Updates the current observation without changing its type; generation fields apply only to a
     * generation-like one.
     *
     * @deprecated Use `updateCurrentSpan()` or `updateCurrentGeneration()`, Python's two methods.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     * @param array<string, int>|null $usageDetails
     */
    public function updateCurrentObservation(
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

    /**
     * Null when tracing is off or nothing is current, as in Python.
     */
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
     * Python's `get_trace_url`: the trace's page in the Langfuse UI, for the given trace or the
     * current one. The project id comes from the public API once and is cached. Null without a
     * trace, without keys or without a project; as in Python, a failed lookup throws (Saloon's
     * request exceptions, where Python raises the API client's errors).
     *
     * @throws \Saloon\Exceptions\Request\RequestException|RuntimeException when Langfuse can't be reached or rejects the keys
     */
    public function getTraceUrl(string|null $traceId = null): string|null
    {
        $traceId = $traceId !== null && $traceId !== '' ? $traceId : $this->currentTraceId();

        if ($traceId === null || ! LangfuseProject::hasKeys()) {
            return null;
        }

        $project = $this->project();
        $projectId = $project->id();

        return $projectId === null ? null : "{$project->baseUrl()}/project/{$projectId}/traces/{$traceId}";
    }

    /**
     * Python's `auth_check`: whether the keys reach a Langfuse project. False when a key is missing;
     * as in Python it throws when Langfuse rejects the keys or they have no project, since this is
     * an explicit diagnostic. It blocks on the API, so keep it out of request paths.
     *
     * @throws RuntimeException
     */
    public function authCheck(): bool
    {
        if (! LangfuseProject::hasKeys()) {
            Log::warning('Langfuse auth check failed: the public or secret key is missing.');

            return false;
        }

        if ($this->project()->projects() === []) {
            throw new RuntimeException('Auth check failed, no project found for the keys provided.');
        }

        return true;
    }

    /**
     * Sends every ended observation and every score buffered so far. Open observations go out once
     * they end.
     */
    public function flush(): void
    {
        $this->tracer()->flush();
    }

    /**
     * Python's `shutdown`: flushes what has ended. Open observations are left alone, as in Python;
     * the end of the request or job deals with them.
     */
    public function shutdown(): void
    {
        $this->flush();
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
     * Python's `get_prompt`; see `LangfusePrompts::getPrompt()`.
     *
     * @param 'text'|'chat' $type
     * @param string|list<array<string, mixed>>|null $fallback
     */
    public function getPrompt(
        string $name,
        int|null $version = null,
        string|null $label = null,
        string $type = 'text',
        int|null $cacheTtlSeconds = null,
        string|array|null $fallback = null,
        int|null $maxRetries = null,
        int|float|null $fetchTimeoutSeconds = null,
    ): TextPrompt|ChatPrompt {
        return $this->prompts()->getPrompt($name, $version, $label, $type, $cacheTtlSeconds, $fallback, $maxRetries, $fetchTimeoutSeconds);
    }

    /**
     * Python's `create_prompt`.
     *
     * @param string|list<array<string, mixed>> $prompt
     * @param list<string> $labels
     * @param list<string>|null $tags
     * @param 'text'|'chat' $type
     * @param array<string, mixed>|null $config
     */
    public function createPrompt(
        string $name,
        string|array $prompt,
        array $labels = [],
        array|null $tags = null,
        string $type = 'text',
        array|null $config = null,
        string|null $commitMessage = null,
    ): TextPrompt|ChatPrompt {
        return $this->prompts()->createPrompt($name, $prompt, $labels, $tags, $type, $config, $commitMessage);
    }

    /**
     * Python's `update_prompt`.
     *
     * @param list<string> $newLabels
     */
    public function updatePrompt(string $name, int $version, array $newLabels = []): TextPrompt|ChatPrompt
    {
        return $this->prompts()->updatePrompt($name, $version, $newLabels);
    }

    /**
     * Python's `clear_prompt_cache`.
     */
    public function clearPromptCache(): void
    {
        $this->prompts()->clearPromptCache();
    }

    private function prompts(): LangfusePrompts
    {
        return Container::getInstance()->make(LangfusePrompts::class);
    }

    private function project(): LangfuseProject
    {
        return Container::getInstance()->make(LangfuseProject::class);
    }

    private function tracer(): Tracer
    {
        return Container::getInstance()->make(Tracer::class);
    }
}
