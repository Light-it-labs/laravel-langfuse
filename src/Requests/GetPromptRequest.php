<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Support\Settings;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Plugins\HasTimeout;
use Saloon\Traits\Request\HasConnector;

/**
 * Retried by the connector as Python's API client retries it; `LangfusePrompts` retries the whole
 * fetch again around that, as Python's `get_prompt` does.
 */
final class GetPromptRequest extends Request
{
    use HasConnector;
    use HasTimeout;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $name,
        private readonly int|null $version = null,
        private readonly string|null $label = null,
        private readonly float|null $timeoutSeconds = null,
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
     * Python's `fetch_timeout_seconds`, defaulting to the SDK-wide timeout; it bounds the connection
     * as well, as httpx's single timeout does.
     */
    public function getRequestTimeout(): float
    {
        return $this->timeoutSeconds ?? Settings::number('langfuse.timeout', 5.0, 0.1, 300.0);
    }

    public function getConnectTimeout(): float
    {
        return $this->getRequestTimeout();
    }

    /**
     * @return array<string, int|string>
     */
    protected function defaultQuery(): array
    {
        return array_filter(
            ['version' => $this->version, 'label' => $this->label],
            static fn (int|string|null $value): bool => $value !== null,
        );
    }
}
