<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

/**
 * OTLP/JSON admits only the integer form of an enum; the `STATUS_CODE_ERROR` name string is not
 * matched by Langfuse, which tests `span.status?.code === 2` to raise an observation to ERROR.
 */
enum OtelStatusCode: int
{
    case Unset = 0;
    case Ok = 1;
    case Error = 2;
}
