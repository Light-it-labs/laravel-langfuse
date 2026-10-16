<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Lightit\Langfuse\Support\Settings;
use Saloon\Contracts\Authenticator;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\BasicAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\Request;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\HasTimeout;

final class LangfuseConnector extends Connector
{
    use AcceptsJson;
    use HasTimeout;

    public int|null $tries = 3;

    public int|null $retryInterval = 1000;

    public bool|null $useExponentialBackoff = true;

    public bool|null $throwOnMaxTries = true;

    protected int $connectTimeout = 5;

    protected int $requestTimeout = 20;

    public function resolveBaseUrl(): string
    {
        return Settings::text('langfuse.host');
    }

    /**
     * The given headers with `langfuse.additional_headers` merged over them, a name in any case
     * replacing the default, as the Python SDK merges them.
     *
     * @param array<string, string> $defaults
     *
     * @return array<string, string>
     */
    public static function withAdditionalHeaders(array $defaults): array
    {
        $additional = Settings::headers('langfuse.additional_headers');
        $overridden = array_map(strtolower(...), array_keys($additional));

        return [
            ...array_filter($defaults, static fn (string $name): bool => ! in_array(strtolower($name), $overridden, true), ARRAY_FILTER_USE_KEY),
            ...$additional,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return self::withAdditionalHeaders([]);
    }

    protected function defaultAuth(): Authenticator
    {
        return new BasicAuthenticator(
            Settings::text('langfuse.public_key'),
            Settings::text('langfuse.secret_key'),
        );
    }

    /**
     * A 400 means the batch itself is malformed — Langfuse rejects an export all-or-nothing — so
     * replaying it only repeats the rejection.
     */
    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        if ($exception instanceof FatalRequestException) {
            return true;
        }

        return in_array($exception->getResponse()->status(), [429, 502, 503, 504], true);
    }
}
