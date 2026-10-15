<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

use Random\RandomException;

/**
 * OTLP/JSON encodes trace and span ids as hex strings, not as the base64 the standard Protobuf
 * JSON mapping would use for a `bytes` field. Langfuse passes a JSON string id through verbatim,
 * so a base64 id is not rejected — it is stored as corrupt text with no error signal.
 */
final readonly class OtelIds
{
    public const TRACE_ID_BYTES = 16;

    public const SPAN_ID_BYTES = 8;

    /**
     * @throws RandomException
     */
    public static function traceId(): string
    {
        return bin2hex(random_bytes(self::TRACE_ID_BYTES));
    }

    /**
     * @throws RandomException
     */
    public static function spanId(): string
    {
        return bin2hex(random_bytes(self::SPAN_ID_BYTES));
    }
}
