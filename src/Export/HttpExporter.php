<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Support\Settings;
use Throwable;

/**
 * Sends ended observations to Langfuse's OTLP endpoint in the calling process, one request per
 * batch that fits the request cap.
 */
final readonly class HttpExporter implements Exporter
{
    public function __construct(
        private LangfuseConnector $connector,
        private ExportPause $pause,
        private int|null $maxRequestBytes = null,
    ) {
    }

    public function export(array $spans): void
    {
        if ($this->pause->isPaused()) {
            $this->pause->reportSkipped(count($spans));

            return;
        }

        try {
            $payloads = OtlpBatches::payloads($spans, $this->maxRequestBytes);
        } catch (Throwable $exception) {
            Log::warning('Could not export traces to Langfuse.', ['reason' => $exception->getMessage()]);

            return;
        }

        foreach ($spans as $span) {
            Settings::debug('Langfuse span queued for export.', $span->describe());
        }

        foreach ($payloads as $payload) {
            $this->send($payload);
        }
    }

    /**
     * Sends one payload. A failure is logged once and the payload dropped, so the next batch still
     * goes out.
     *
     * @param array<string, mixed> $payload
     */
    public function send(array $payload): void
    {
        if ($this->pause->isPaused()) {
            $this->pause->reportSkipped(1);

            return;
        }

        try {
            $response = $this->connector->send(new ExportTracesRequest($payload));

            Settings::debug('Langfuse export sent.', ['status' => $response->status()]);

            if ($response->failed()) {
                Log::warning('Could not export traces to Langfuse.', ['status' => $response->status()]);

                // A 400 or 413 is this batch's fault, not Langfuse's health, so the next one still goes.
                if (! in_array($response->status(), [400, 413], true)) {
                    $this->pause->pause();
                }
            }
        } catch (Throwable $exception) {
            // A lost batch is never observable downstream either way, so it must not fail the app.
            Log::warning('Could not export traces to Langfuse.', ['reason' => $exception->getMessage()]);
            $this->pause->pause();
        }
    }
}
