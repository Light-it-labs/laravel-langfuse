<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\Data\Usage;
use Lightit\Langfuse\Jobs\ExportTracesJob;
use Lightit\Langfuse\Otel\LangfuseAttributes;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelStatusCode;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Otel\PendingGeneration;
use Throwable;

/**
 * Collects one Langfuse trace per traced action: a root span for the user-facing action, and a
 * child generation span per provider attempt. The two attempts of a fallback carry different
 * `invocationId`s from laravel/ai and would otherwise surface as two unrelated traces, so the
 * trace and root span ids are held in Context rather than derived from the invocation.
 *
 * Every entry point is self-guarding: telemetry runs inside the user-facing request and must never
 * be able to fail or slow it.
 */
final class LangfuseTracer
{
    public const CONTEXT_TRACE_ID = 'langfuse.trace_id';

    public const CONTEXT_ROOT_SPAN_ID = 'langfuse.root_span_id';

    /** @var array<int, OtelSpan> */
    private array $spans = [];

    /** @var array<string, PendingGeneration> */
    private array $openGenerations = [];

    private OtelTimestamp|null $rootStartedAt = null;

    private string $rootName = '';

    /** @var array<string, string|int|float|bool|array<int, string>> */
    private array $rootAttributes = [];

    /**
     * Langfuse filters observations, not traces, by these, so every span repeats them the way the
     * Python SDK's `propagate_attributes` does.
     *
     * @var array<string, string|int|float|bool|array<int, string>>
     */
    private array $traceAttributes = [];

    private OtelStatusCode $rootStatus = OtelStatusCode::Unset;

    private string|null $rootStatusMessage = null;

    public function isEnabled(): bool
    {
        return Config::boolean('langfuse.enabled');
    }

    /**
     * @param array<int, string> $tags
     */
    public function startTrace(
        string $name,
        string $input,
        string|null $userId = null,
        string|null $sessionId = null,
        array $tags = [],
    ): void {
        $this->safely(function () use ($name, $input, $userId, $sessionId, $tags): void {
            Context::add(self::CONTEXT_TRACE_ID, OtelIds::traceId());
            Context::add(self::CONTEXT_ROOT_SPAN_ID, OtelIds::spanId());

            $this->rootName = $name;
            $this->rootStartedAt = OtelTimestamp::now();
            $this->traceAttributes = self::withoutNulls([
                LangfuseAttributes::ENVIRONMENT => Config::string('app.env'),
                LangfuseAttributes::USER_ID => $userId,
                LangfuseAttributes::SESSION_ID => $sessionId,
                LangfuseAttributes::TRACE_TAGS => $tags === [] ? null : $tags,
            ]);
            $this->rootAttributes = self::withoutNulls([
                LangfuseAttributes::OBSERVATION_TYPE => LangfuseAttributes::TYPE_SPAN,
                LangfuseAttributes::TRACE_NAME => $name,
                LangfuseAttributes::OBSERVATION_INPUT => $this->content($input),
            ]);
        });
    }

    public function endTrace(string $output): void
    {
        $this->safely(function () use ($output): void {
            $this->rootAttributes = self::withoutNulls([
                ...$this->rootAttributes,
                LangfuseAttributes::OBSERVATION_OUTPUT => $this->content($output),
            ]);
            $this->rootStatus = OtelStatusCode::Ok;
        });
    }

    public function failTrace(string $message): void
    {
        $this->safely(function () use ($message): void {
            $this->rootAttributes = [
                ...$this->rootAttributes,
                LangfuseAttributes::OBSERVATION_LEVEL => LangfuseAttributes::LEVEL_ERROR,
                LangfuseAttributes::OBSERVATION_STATUS_MESSAGE => $message,
            ];
            $this->rootStatus = OtelStatusCode::Error;
            $this->rootStatusMessage = $message;
        });
    }

    /**
     * The generation takes its name from the trace, so a trace and its generations read as one
     * feature in Langfuse rather than as the Agent class that happened to serve it.
     */
    public function openGeneration(
        string $invocationId,
        Agent $agent,
        string $prompt,
        string $model,
        string|null $provider,
    ): void {
        $this->safely(function () use ($invocationId, $agent, $prompt, $model, $provider): void {
            // laravel/ai dispatches PromptingAgent before it calls instructions() and schema(), so
            // both are resolved here. LangfusePrompts publishes the prompt version to Context as a
            // side effect of instructions(), which is what lets this very attempt link to it.
            $instructions = (string) $agent->instructions();
            $schema = $agent instanceof HasStructuredOutput
                ? json_encode((new ObjectSchema($agent->schema(new JsonSchemaTypeFactory())))->toSchema())
                : null;

            $this->openGenerations[$invocationId] = new PendingGeneration(
                spanId: OtelIds::spanId(),
                name: $this->rootName,
                startedAt: OtelTimestamp::now(),
                attributes: self::withoutNulls([
                    LangfuseAttributes::OBSERVATION_TYPE => LangfuseAttributes::TYPE_GENERATION,
                    LangfuseAttributes::OBSERVATION_MODEL_NAME => $model,
                    LangfuseAttributes::OBSERVATION_INPUT => $this->content((string) json_encode([
                        ['role' => 'system', 'content' => $instructions],
                        ['role' => 'user', 'content' => $prompt],
                    ])),
                    LangfuseAttributes::OBSERVATION_METADATA_PREFIX . 'output_schema' => is_string($schema)
                        ? $this->content($schema)
                        : null,
                    // Langfuse only honours prompt linking on a generation observation, which is
                    // exactly what this span is; a fallback prompt has no version to link.
                    LangfuseAttributes::OBSERVATION_PROMPT_NAME => $this->promptName(),
                    LangfuseAttributes::OBSERVATION_PROMPT_VERSION => $this->promptVersion(),
                    'gen_ai.system' => $provider,
                ]),
            );
        });
    }

    public function recordProviderTime(string $invocationId, float $milliseconds): void
    {
        $this->safely(function () use ($invocationId, $milliseconds): void {
            if (! isset($this->openGenerations[$invocationId])) {
                return;
            }

            $this->openGenerations[$invocationId]->attributes['gen_ai.provider.duration_ms'] = $milliseconds;
        });
    }

    public function recordFailover(string $invocationId): void
    {
        $this->safely(function () use ($invocationId): void {
            if (! isset($this->openGenerations[$invocationId])) {
                return;
            }

            $this->openGenerations[$invocationId]->attributes['gen_ai.request.failed_over'] = true;
        });
    }

    public function closeGeneration(string $invocationId, string $output, string|null $model, Usage $usage): void
    {
        $this->safely(function () use ($invocationId, $output, $model, $usage): void {
            $attributes = self::withoutNulls([
                LangfuseAttributes::OBSERVATION_OUTPUT => $this->content($output),
                LangfuseAttributes::OBSERVATION_MODEL_NAME => $model,
                // Langfuse mangles a kvlistValue attribute into a raw JSON dump of the AnyValue
                // wrapper, so the usage map travels as a pre-serialized JSON string instead.
                LangfuseAttributes::OBSERVATION_USAGE_DETAILS => json_encode(self::usageDetails($usage)),
            ]);

            $this->close($invocationId, $attributes, OtelStatusCode::Ok);
        });
    }

    public function failGeneration(string $invocationId, string $message): void
    {
        $this->safely(function () use ($invocationId, $message): void {
            $this->close(
                $invocationId,
                [
                    LangfuseAttributes::OBSERVATION_LEVEL => LangfuseAttributes::LEVEL_ERROR,
                    LangfuseAttributes::OBSERVATION_STATUS_MESSAGE => $message,
                ],
                OtelStatusCode::Error,
                $message,
            );
        });
    }

    public function flush(): void
    {
        $this->safely(function (): void {
            $traceId = $this->traceId();
            $rootSpanId = $this->rootSpanId();

            if ($traceId === null || $rootSpanId === null || $this->rootStartedAt === null) {
                return;
            }

            $this->spans[] = new OtelSpan(
                traceId: $traceId,
                spanId: $rootSpanId,
                parentSpanId: null,
                name: $this->rootName,
                startTimeUnixNano: $this->rootStartedAt->toNanoString(),
                endTimeUnixNano: OtelTimestamp::now()->toNanoString(),
                attributes: [...$this->traceAttributes, ...$this->rootAttributes],
                statusCode: $this->rootStatus,
                statusMessage: $this->rootStatusMessage,
            );

            ExportTracesJob::dispatch(
                OtelTracePayload::wrap($this->spans, Config::string('app.name')),
            )->onQueue(Config::string('langfuse.queue'));

            $this->reset();
        });
    }

    /**
     * @param array<string, string|int|float|bool|array<int, string>> $attributes
     */
    private function close(
        string $invocationId,
        array $attributes,
        OtelStatusCode $status,
        string|null $statusMessage = null,
    ): void {
        $generation = $this->openGenerations[$invocationId] ?? null;
        $traceId = $this->traceId();
        $rootSpanId = $this->rootSpanId();

        if ($generation === null || $traceId === null || $rootSpanId === null) {
            return;
        }

        unset($this->openGenerations[$invocationId]);

        $this->spans[] = new OtelSpan(
            traceId: $traceId,
            spanId: $generation->spanId,
            parentSpanId: $rootSpanId,
            name: $generation->name,
            startTimeUnixNano: $generation->startedAt->toNanoString(),
            endTimeUnixNano: OtelTimestamp::now()->toNanoString(),
            attributes: [...$this->traceAttributes, ...$generation->attributes, ...$attributes],
            statusCode: $status,
            statusMessage: $statusMessage,
        );
    }

    private function traceId(): string|null
    {
        $traceId = Context::get(self::CONTEXT_TRACE_ID);

        return is_string($traceId) ? $traceId : null;
    }

    private function rootSpanId(): string|null
    {
        $rootSpanId = Context::get(self::CONTEXT_ROOT_SPAN_ID);

        return is_string($rootSpanId) ? $rootSpanId : null;
    }

    private function promptName(): string|null
    {
        $name = Context::get(LangfusePrompts::CONTEXT_PROMPT_NAME);

        return is_string($name) ? $name : null;
    }

    private function promptVersion(): int|null
    {
        $version = Context::get(LangfusePrompts::CONTEXT_PROMPT_VERSION);

        return is_int($version) ? $version : null;
    }

    private function content(string $value): string|null
    {
        return Config::boolean('langfuse.capture_content') ? $value : null;
    }

    /**
     * Gemini reports cached input apart from `promptTokens` and reasoning apart from
     * `completionTokens`, so the four parts are disjoint and sum to the billed total.
     *
     * @return array{input: int, input_cache_read: int, output: int, output_reasoning: int, total: int}
     */
    private static function usageDetails(Usage $usage): array
    {
        return [
            'input' => $usage->promptTokens,
            'input_cache_read' => $usage->cacheReadInputTokens,
            'output' => $usage->completionTokens,
            'output_reasoning' => $usage->reasoningTokens,
            'total' => $usage->promptTokens
                + $usage->cacheReadInputTokens
                + $usage->completionTokens
                + $usage->reasoningTokens,
        ];
    }

    /**
     * @param array<string, string|int|float|bool|array<int, string>|null> $attributes
     *
     * @return array<string, string|int|float|bool|array<int, string>>
     */
    private static function withoutNulls(array $attributes): array
    {
        return array_filter($attributes, static fn (mixed $value): bool => $value !== null);
    }

    private function reset(): void
    {
        $this->spans = [];
        $this->openGenerations = [];
        $this->rootStartedAt = null;
        $this->rootName = '';
        $this->rootAttributes = [];
        $this->traceAttributes = [];
        $this->rootStatus = OtelStatusCode::Unset;
        $this->rootStatusMessage = null;

        Context::forget(self::CONTEXT_TRACE_ID);
        Context::forget(self::CONTEXT_ROOT_SPAN_ID);
        Context::forget(LangfusePrompts::CONTEXT_PROMPT_NAME);
        Context::forget(LangfusePrompts::CONTEXT_PROMPT_VERSION);
    }

    private function safely(callable $operation): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            $operation();
        } catch (Throwable $exception) {
            Log::warning('Langfuse tracing failed.', ['reason' => $exception->getMessage()]);
        }
    }
}
