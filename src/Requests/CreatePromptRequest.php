<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Support\Settings;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;
use Saloon\Traits\Plugins\HasTimeout;
use Saloon\Traits\Request\HasConnector;

final class CreatePromptRequest extends Request implements HasBody
{
    use HasConnector;
    use HasJsonBody;
    use HasTimeout;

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
        return '/api/public/v2/prompts';
    }

    public function getRequestTimeout(): float
    {
        return Settings::number('langfuse.timeout', 5.0, 0.1, 300.0);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultBody(): array
    {
        return $this->payload;
    }
}
