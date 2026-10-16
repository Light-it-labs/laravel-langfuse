<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

/**
 * The observation types the Python SDK v5 emits as `langfuse.observation.type`. Langfuse renders
 * each one differently, and only the generation-like ones are priced.
 */
enum ObservationType: string
{
    case Span = 'span';
    case Generation = 'generation';
    case Agent = 'agent';
    case Tool = 'tool';
    case Chain = 'chain';
    case Retriever = 'retriever';
    case Evaluator = 'evaluator';
    case Guardrail = 'guardrail';
    case Embedding = 'embedding';
    case Event = 'event';

    /**
     * Only these carry model, model parameters, usage, completion start time and a prompt link;
     * Langfuse ignores those fields on every other type.
     */
    public function isGenerationLike(): bool
    {
        return $this === self::Generation || $this === self::Embedding;
    }
}
