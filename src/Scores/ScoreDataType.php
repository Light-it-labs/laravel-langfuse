<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Scores;

/**
 * The Python SDK's `ScoreDataType`. Numeric and boolean scores take a number (a boolean is sent as
 * 1.0 or 0.0); the others take a string. Left out, Langfuse infers NUMERIC or CATEGORICAL from the
 * value.
 */
enum ScoreDataType: string
{
    case Numeric = 'NUMERIC';
    case Boolean = 'BOOLEAN';
    case Categorical = 'CATEGORICAL';
    case Text = 'TEXT';
    case Correction = 'CORRECTION';
}
