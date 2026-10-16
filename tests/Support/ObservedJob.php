<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Lightit\Langfuse\Facades\Langfuse;

/**
 * A queued unit of work that opens an observation, standing in for a queued agent.
 */
final class ObservedJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Langfuse::observe('queued-work', fn (): null => null);
    }
}
