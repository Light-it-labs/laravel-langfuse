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

final class UpdatePromptVersionRequest extends Request implements HasBody
{
    use HasConnector;
    use HasJsonBody;
    use HasTimeout;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::PATCH;

    /**
     * @param list<string> $newLabels
     */
    public function __construct(
        private readonly string $name,
        private readonly int $version,
        private readonly array $newLabels,
    ) {
    }

    public function resolveEndpoint(): string
    {
        return '/api/public/v2/prompts/' . rawurlencode($this->name) . '/versions/' . $this->version;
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
        return ['newLabels' => $this->newLabels];
    }
}
