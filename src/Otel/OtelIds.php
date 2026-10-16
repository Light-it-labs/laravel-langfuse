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
     * The Python SDK's `create_trace_id(seed=...)`: the first 16 bytes of the seed's SHA-256, so an
     * external id (a request id, a ticket number) always maps to the same trace in both SDKs.
     */
    public static function traceIdFromSeed(string $seed): string
    {
        return substr(hash('sha256', $seed), 0, self::TRACE_ID_BYTES * 2);
    }

    public static function isTraceId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $id) === 1 && $id !== str_repeat('0', 32);
    }

    public static function isSpanId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16}$/', $id) === 1 && $id !== str_repeat('0', 16);
    }

    /**
     * @throws RandomException
     */
    public static function spanId(): string
    {
        return bin2hex(random_bytes(self::SPAN_ID_BYTES));
    }
}
