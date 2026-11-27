<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Support\Settings;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasStringBody;
use Saloon\Traits\Plugins\HasTimeout;
use Saloon\Traits\Request\HasConnector;

/**
 * One OTLP/JSON batch, gzipped unless `langfuse.otel_compression` says "none", as the Python SDK
 * sends it.
 */
final class ExportTracesRequest extends Request implements HasBody
{
    use HasConnector;
    use HasStringBody;
    use HasTimeout;

    public const INGESTION_VERSION = '4';

    /**
     * One try per request: HttpExporter retries the batch the way OpenTelemetry's exporter does.
     */
    public int|null $tries = 1;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::POST;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload,
        private readonly float|null $timeoutSeconds = null,
    ) {
    }

    public const DEFAULT_PATH = '/api/public/otel/v1/traces';

    public function resolveEndpoint(): string
    {
        $path = Settings::text('langfuse.otel_traces_export_path');

        return $path === '' ? self::DEFAULT_PATH : '/' . ltrim($path, '/');
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /**
     * A Langfuse that doesn't accept the connection should fail fast; only a slow answer may take
     * the whole timeout.
     */
    public function getConnectTimeout(): float
    {
        return min(LangfuseConnector::MAX_EXPORT_CONNECT_SECONDS, $this->getRequestTimeout());
    }

    /**
     * What is left of the export's deadline, else `langfuse.timeout`.
     */
    public function getRequestTimeout(): float
    {
        return $this->timeoutSeconds ?? Settings::timeout();
    }

    /**
     * Langfuse requires a direct exporter to declare the ingestion version it speaks; without it
     * the request is not routed to the real-time v4 write path. The SDK headers are the Python
     * SDK's, matching the envelope (see OtelTracePayload). `langfuse.additional_headers` replaces
     * any of them, whatever its case.
     *
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'x-langfuse-sdk-name' => OtelTracePayload::SDK_NAME,
            'x-langfuse-sdk-version' => OtelTracePayload::SDK_VERSION,
            'x-langfuse-public-key' => Settings::text('langfuse.public_key'),
            'x-langfuse-ingestion-version' => self::INGESTION_VERSION,
        ];

        if (Settings::gzip()) {
            $headers['Content-Encoding'] = 'gzip';
        }

        return LangfuseConnector::withAdditionalHeaders($headers);
    }

    protected function defaultBody(): string
    {
        $json = json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! Settings::gzip()) {
            return $json;
        }

        $body = gzencode($json);

        return $body === false ? '' : $body;
    }
}
