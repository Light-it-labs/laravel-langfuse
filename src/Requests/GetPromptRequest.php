<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Request\HasConnector;

final class GetPromptRequest extends Request
{
    use HasConnector;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $name,
        private readonly string $label,
    ) {
    }

    /**
     * A prompt name may be folder-nested, and Langfuse expects the separator encoded rather than
     * read as a path segment, so the whole name is escaped instead of interpolated raw.
     */
    public function resolveEndpoint(): string
    {
        return '/api/public/v2/prompts/' . rawurlencode($this->name);
    }

    /**
     * @return array<string, string>
     */
    protected function defaultQuery(): array
    {
        return ['label' => $this->label];
    }
}
