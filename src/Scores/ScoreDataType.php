<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Scores;

/**
 * Numeric and boolean scores take a number; the others a string. Left out, Langfuse infers NUMERIC
 * or CATEGORICAL from the value.
 */
enum ScoreDataType: string
{
    case Numeric = 'NUMERIC';
    case Boolean = 'BOOLEAN';
    case Categorical = 'CATEGORICAL';
    case Text = 'TEXT';
    case Correction = 'CORRECTION';
}
