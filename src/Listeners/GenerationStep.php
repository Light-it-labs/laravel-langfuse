<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Illuminate\Http\Client\Request;
use Lightit\Langfuse\Tracing\Observation;

/**
 * @internal One step's generation, with what the listener learns about it between `StartingStep`
 * and the step's end: the HTTP request laravel/ai sent for it, and the model parameters read from
 * that request.
 */
final class GenerationStep
{
    public Request|null $request = null;

    /**
     * @param array<string, mixed> $modelParameters
     */
    public function __construct(
        public readonly Observation $observation,
        public readonly WireApi $api,
        public readonly string $model,
        public readonly bool $streamed,
        public array $modelParameters,
    ) {
    }
}
