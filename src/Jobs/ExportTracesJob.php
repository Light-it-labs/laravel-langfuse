<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Lightit\Langfuse\Export\HttpExporter;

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

    /**
     * A 200 only means Langfuse accepted the batch for async conversion, so a lost export is never
     * observable downstream either way; the exporter logs it and the job never fails the queue.
     */
    public function handle(HttpExporter $exporter): void
    {
        $exporter->send($this->payload);
    }
}
