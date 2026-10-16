<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Facades;

use Illuminate\Support\Facades\Facade;
use Lightit\Langfuse\Langfuse as LangfuseManager;
use Lightit\Langfuse\Testing\LangfuseFake;

/**
 * @method static mixed observe(string $name, \Closure $callback, \Lightit\Langfuse\Tracing\ObservationType|string $as = \Lightit\Langfuse\Tracing\ObservationType::Span, mixed $input = null, array<string, mixed> $metadata = [], string|null $version = null, string|null $traceId = null, string|null $parentObservationId = null)
 * @method static \Lightit\Langfuse\Tracing\Observation startObservation(string $name, \Lightit\Langfuse\Tracing\ObservationType|string $as = \Lightit\Langfuse\Tracing\ObservationType::Span, mixed $input = null, array<string, mixed> $metadata = [], string|null $version = null, string|null $traceId = null, string|null $parentObservationId = null, string|null $model = null, array<string, mixed>|null $modelParameters = null, string|null $promptName = null, int|null $promptVersion = null)
 * @method static mixed propagateAttributes(\Closure $callback, string|null $userId = null, string|null $sessionId = null, array<int, string> $tags = [], array<string, mixed> $metadata = [], string|null $version = null, string|null $traceName = null, string|null $environment = null)
 * @method static void updateCurrentObservation(mixed $input = null, mixed $output = null, array<string, mixed>|null $metadata = null, \Lightit\Langfuse\Tracing\ObservationLevel|null $level = null, string|null $statusMessage = null, string|null $version = null, string|null $model = null, array<string, mixed>|null $modelParameters = null, array<string, int>|null $usageDetails = null, \Lightit\Langfuse\Otel\OtelTimestamp|null $completionStartTime = null, string|null $promptName = null, int|null $promptVersion = null)
 * @method static string|null currentTraceId()
 * @method static string|null currentObservationId()
 * @method static string createTraceId(string|null $seed = null)
 * @method static void setCurrentTraceAsPublic()
 * @method static void flush()
 * @method static void mask(\Closure $mask)
 * @method static \Lightit\Langfuse\Prompts\TextPrompt|\Lightit\Langfuse\Prompts\ChatPrompt getPrompt(string $name, int|null $version = null, string|null $label = null, string $type = 'text', int|null $cacheTtlSeconds = null, string|array<int, array<string, mixed>>|null $fallback = null, int|null $maxRetries = null, int|float|null $fetchTimeoutSeconds = null)
 * @method static \Lightit\Langfuse\Prompts\TextPrompt|\Lightit\Langfuse\Prompts\ChatPrompt createPrompt(string $name, string|array<int, array<string, mixed>> $prompt, array<int, string> $labels = [], array<int, string>|null $tags = null, string $type = 'text', array<string, mixed>|null $config = null, string|null $commitMessage = null)
 * @method static \Lightit\Langfuse\Prompts\TextPrompt|\Lightit\Langfuse\Prompts\ChatPrompt updatePrompt(string $name, int $version, array<int, string> $newLabels = [])
 * @method static void clearPromptCache()
 *
 * @see LangfuseManager
 */
final class Langfuse extends Facade
{
    /**
     * Swaps the export for an in-memory recorder to assert against, as `Event::fake()` does.
     */
    public static function fake(): LangfuseFake
    {
        return LangfuseFake::install();
    }

    protected static function getFacadeAccessor(): string
    {
        return LangfuseManager::class;
    }
}
