<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use RuntimeException;

/**
 * Python's "SDK is not correctly initialized" error: prompt management was called while a key is
 * missing, so the client never started. Raised even when a fallback was given, as in Python.
 */
final class SdkNotInitialized extends RuntimeException
{
    public static function make(): self
    {
        return new self('SDK is not correctly initialized. Check the init logs for more details.');
    }
}
