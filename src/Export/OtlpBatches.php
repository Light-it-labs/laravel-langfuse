<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Support\Settings;
use Throwable;

/**
 * Packs spans into OTLP payloads that each stay under the request cap, measured on the JSON before
 * compression. The Python SDK drops a batch over its cap; splitting first means only a span that
 * could never fit is lost.
 */
final class OtlpBatches
{
    /**
     * The Python SDK's default `LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES`.
     */
    public const int MAX_REQUEST_BYTES = 64 * 1024 * 1024;

    /**
     * @param list<OtelSpan> $spans
     *
     * @return list<array<string, mixed>>
     */
    public static function payloads(array $spans, int|null $maxBytes = null): array
    {
        $maxBytes ??= Settings::positiveInteger('langfuse.otel_max_batch_size_bytes', self::MAX_REQUEST_BYTES);
        $serviceName = Settings::text('app.name', 'laravel');
        $envelope = strlen(json_encode(OtelTracePayload::wrap([], $serviceName), JSON_THROW_ON_ERROR));

        $payloads = [];
        $batch = [];
        $size = $envelope;

        foreach ($spans as $span) {
            try {
                $bytes = strlen(json_encode($span->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            } catch (Throwable $exception) {
                Log::warning('Dropped a Langfuse span that could not be encoded.', ['reason' => $exception->getMessage()]);

                continue;
            }

            if ($envelope + $bytes > $maxBytes) {
                // Never the payload itself: it may hold content the mask was meant to keep out of logs.
                Log::warning('Dropped a Langfuse span larger than the export request cap.', [
                    'bytes' => $bytes,
                    'limit' => $maxBytes,
                ]);

                continue;
            }

            $separator = $batch === [] ? 0 : 1;

            if ($size + $separator + $bytes > $maxBytes) {
                $payloads[] = OtelTracePayload::wrap($batch, $serviceName);
                $batch = [];
                $size = $envelope;
                $separator = 0;
            }

            $batch[] = $span;
            $size += $separator + $bytes;
        }

        if ($batch !== []) {
            $payloads[] = OtelTracePayload::wrap($batch, $serviceName);
        }

        return $payloads;
    }
}
