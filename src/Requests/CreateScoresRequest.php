<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Requests;

use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Support\Settings;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasStringBody;
use Saloon\Traits\Plugins\HasTimeout;
use Saloon\Traits\Request\HasConnector;

/**
 * A batch of scores, sent as a JSON list as the Python SDK 5.0.2 sends it. Langfuse answers 202
 * when it accepts all of them and 207 with counts when it rejects some.
 */
final class CreateScoresRequest extends Request implements HasBody
{
    use HasConnector;
    use HasStringBody;
    use HasTimeout;

    /**
     * Zero fractions are kept, so a score of 1 goes out as 1.0, byte for byte what Python sends.
     */
    private const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * One try per request: HttpExporter retries the batch with the score consumer's policy.
     */
    public int|null $tries = 1;

    protected string $connector = LangfuseConnector::class;

    protected Method $method = Method::POST;

    /**
     * @param list<array<string, mixed>> $scores
     */
    public function __construct(
        private readonly array $scores,
        private readonly float|null $timeoutSeconds = null,
    ) {
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::ENCODE_FLAGS);
    }

    public function resolveEndpoint(): string
    {
        return '/api/public/scores';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function scores(): array
    {
        return $this->scores;
    }

    public function getConnectTimeout(): float
    {
        return min(LangfuseConnector::MAX_EXPORT_CONNECT_SECONDS, $this->getRequestTimeout());
    }

    public function getRequestTimeout(): float
    {
        return $this->timeoutSeconds ?? Settings::timeout();
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return LangfuseConnector::withAdditionalHeaders(['Content-Type' => 'application/json']);
    }

    protected function defaultBody(): string
    {
        return self::encode($this->scores);
    }
}
