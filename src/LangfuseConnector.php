<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Support\Sleep;
use Lightit\Langfuse\Support\CaBundle;
use Lightit\Langfuse\Support\Settings;
use Saloon\Contracts\Authenticator;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\BasicAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\HasTimeout;
use WeakMap;

/**
 * The Langfuse public API, retried as the Python SDK's generated API client retries it: two
 * retries on 408, 409, 429 and any 5xx, waiting what Retry-After or X-RateLimit-Reset asks (at
 * most a minute), else 1 s, 2 s with ±10 % jitter. Connection errors aren't retried there either.
 * The OTLP export opts out with a single try; see ExportTracesRequest.
 */
final class LangfuseConnector extends Connector
{
    use AcceptsJson;
    use HasTimeout;

    private const float INITIAL_RETRY_DELAY_SECONDS = 1.0;

    private const float MAX_RETRY_DELAY_SECONDS = 60.0;

    private const float JITTER_FACTOR = 0.2;

    public int|null $tries = 3;

    /**
     * The wait happens in handleRetry(), where the response's headers are known.
     */
    public int|null $retryInterval = 0;

    public bool|null $throwOnMaxTries = true;

    /** @var WeakMap<Request, int> */
    private WeakMap $retries;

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

    /**
     * @return array<string, mixed>
     */
    protected function defaultConfig(): array
    {
        $caBundle = CaBundle::path();

        return $caBundle === null ? [] : ['verify' => $caBundle];
    }

    protected function defaultAuth(): Authenticator
    {
        return new BasicAuthenticator(
            Settings::text('langfuse.public_key'),
            Settings::text('langfuse.secret_key'),
        );
    }

    /**
     * Python's `_should_retry` and `_retry_timeout`.
     */
    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        if ($exception instanceof FatalRequestException) {
            return false;
        }

        $response = $exception->getResponse();
        $status = $response->status();

        if ($status < 500 && ! in_array($status, [429, 408, 409], true)) {
            return false;
        }

        $this->retries ??= new WeakMap();
        $retries = $this->retries[$request] ?? 0;
        $this->retries[$request] = $retries + 1;

        Sleep::usleep((int) round(self::retryDelay($response, $retries) * 1_000_000));

        return true;
    }

    /**
     * Seconds to wait before retry number `$retries` (from 0).
     */
    public static function retryDelay(Response $response, int $retries): float
    {
        $retryAfter = self::retryAfter($response);

        if ($retryAfter !== null && $retryAfter > 0) {
            return min($retryAfter, self::MAX_RETRY_DELAY_SECONDS);
        }

        $reset = $response->header('x-ratelimit-reset');

        if (is_string($reset) && preg_match('/^-?\d+$/', trim($reset)) === 1 && (int) $reset - time() > 0) {
            return min((int) $reset - time(), self::MAX_RETRY_DELAY_SECONDS) * (1 + self::random() * self::JITTER_FACTOR);
        }

        $backoff = min(self::INITIAL_RETRY_DELAY_SECONDS * 2 ** $retries, self::MAX_RETRY_DELAY_SECONDS);

        return $backoff * (1 + (self::random() - 0.5) * self::JITTER_FACTOR);
    }

    /**
     * Python's `_parse_retry_after`: Retry-After in seconds or as an HTTP date. Python also reads
     * `retry-after-ms`, but compares the header string with 0, which raises and is swallowed, so in
     * effect it never applies; it is left out here to wait exactly as long.
     */
    private static function retryAfter(Response $response): float|null
    {
        $retryAfter = $response->header('retry-after');

        if (! is_string($retryAfter)) {
            return null;
        }

        if (preg_match('/^\s*\d+\s*$/', $retryAfter) === 1) {
            return (float) trim($retryAfter);
        }

        $date = strtotime($retryAfter);

        return $date === false ? null : max(0.0, (float) ($date - time()));
    }

    private static function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }
}
