<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Throwable;

class ExportTracesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(public readonly array $payload)
    {
    }

    public function handle(LangfuseConnector $connector): void
    {
        try {
            $connector->send(new ExportTracesRequest($this->payload));
        } catch (Throwable $exception) {
            // A 200 here only means Langfuse accepted the batch for async conversion, so a lost
            // export is never observable downstream either way — it must not fail the queue.
            Log::warning('Could not export traces to Langfuse.', ['reason' => $exception->getMessage()]);
        }
    }
}
