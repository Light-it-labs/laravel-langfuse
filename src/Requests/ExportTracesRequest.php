<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;
use Saloon\Traits\Request\HasConnector;

final class ExportTracesRequest extends Request implements HasBody
{
    use HasConnector;
    use HasJsonBody;

    public const INGESTION_VERSION = '4';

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
     * Langfuse requires a direct exporter to declare the ingestion version it speaks; without it
     * the request is not routed to the real-time v4 write path.
     *
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return ['x-langfuse-ingestion-version' => self::INGESTION_VERSION];
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultBody(): array
    {
        return $this->payload;
    }
}
