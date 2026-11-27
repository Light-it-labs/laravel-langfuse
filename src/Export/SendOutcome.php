<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Saloon\Http\Response;

/**
 * How one retried send ended: delivered, rejected with a status no retry would change, or given
 * up on after the tries or the deadline ran out.
 */
final readonly class SendOutcome
{
    private function __construct(
        public bool $delivered,
        public bool $retryable,
        public int|null $status,
        public string $reason,
        public Response|null $response = null,
    ) {
    }

    public static function delivered(Response $response): self
    {
        return new self(true, false, $response->status(), '', $response);
    }

    public static function rejected(int $status, string $reason): self
    {
        return new self(false, false, $status, $reason);
    }

    public static function gaveUp(int|null $status, string $reason): self
    {
        return new self(false, true, $status, $reason);
    }
}
