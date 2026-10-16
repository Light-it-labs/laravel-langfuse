<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

/**
 * Starts an observation and never ends it, the way a crash between two laravel/ai events does.
 */
final class LeavesObservationOpenJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly bool $fails = false)
    {
    }

    public function handle(Tracer $tracer): void
    {
        $tracer->startObservation('job-work');

        if ($this->fails) {
            throw new RuntimeException('Synthetic job failure.');
        }
    }
}
