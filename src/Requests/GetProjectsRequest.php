<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Request\HasConnector;

/**
 * The projects the API keys belong to: one, for a project's keys.
 */
final class GetProjectsRequest extends Request
{
    use HasConnector;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return '/api/public/projects';
    }
}
