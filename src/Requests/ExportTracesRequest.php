<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasStringBody;
use Saloon\Traits\Plugins\HasTimeout;
use Saloon\Traits\Request\HasConnector;

/**
 * One OTLP/JSON batch, gzipped as the Python SDK sends it by default.
 */
final class ExportTracesRequest extends Request implements HasBody
{
    use HasConnector;
    use HasStringBody;
    use HasTimeout;

    public const INGESTION_VERSION = '4';

    /**
     * A failed batch is logged and dropped, as in the Python SDK: retrying with the connector's
     * backoff would hold the end of a request or job for seconds per batch.
     */
    public int|null $tries = 1;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::POST;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(private readonly array $payload)
    {
    }

    public function resolveEndpoint(): string
    {
        return '/api/public/otel/v1/traces';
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
        return min(2.0, $this->getRequestTimeout());
    }

    public function getRequestTimeout(): float
    {
        $timeout = Config::get('langfuse.timeout');

        return is_numeric($timeout) ? (float) $timeout : 5.0;
    }

    /**
     * Langfuse requires a direct exporter to declare the ingestion version it speaks; without it
     * the request is not routed to the real-time v4 write path. The SDK headers mirror what the
     * official SDKs send, under this package's own name.
     *
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Content-Encoding' => 'gzip',
            'x-langfuse-ingestion-version' => self::INGESTION_VERSION,
            'x-langfuse-sdk-name' => OtelTracePayload::SDK_NAME,
            'x-langfuse-sdk-version' => OtelTracePayload::sdkVersion(),
        ];
    }

    protected function defaultBody(): string
    {
        $body = gzencode(json_encode($this->payload, JSON_THROW_ON_ERROR));

        return $body === false ? '' : $body;
    }
}
