<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Support;

use Lightit\Langfuse\Prompts\PromptRequestFailed;
use Saloon\Exceptions\Request\RequestException;
use Throwable;

/**
 * The log context for a swallowed exception. Never the message: a Saloon `RequestException` quotes
 * the response body, which can echo the prompts and outputs sent, and apps relay log lines to
 * third parties such as Sentry breadcrumbs.
 */
final class ExceptionContext
{
    /**
     * @return array{exception: class-string<Throwable>, status: int|null}
     */
    public static function of(Throwable $exception): array
    {
        return [
            'exception' => $exception::class,
            'status' => match (true) {
                $exception instanceof RequestException => $exception->getResponse()->status(),
                $exception instanceof PromptRequestFailed => $exception->status,
                default => null,
            },
        ];
    }
}
