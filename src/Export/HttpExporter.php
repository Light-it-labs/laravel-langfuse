<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Support\ExceptionContext;
use Lightit\Langfuse\Support\Settings;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Response;
use Throwable;

/**
 * Sends ended observations to Langfuse's OTLP endpoint in the calling process, one request per
 * batch that fits the request cap. Each batch is retried as OpenTelemetry's OTLP HTTP exporter
 * retries it for the Python SDK; after a batch finally fails, the export pause takes over.
 */
final readonly class HttpExporter implements Exporter
{
    private const int MAX_RETRIES = 6;

    private const float JITTER = 0.2;

    private const array RETRYABLE_STATUSES = [429, 502, 503, 504];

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
            Log::warning('Could not export traces to Langfuse.', ExceptionContext::of($exception));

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
     * Sends one payload as OpenTelemetry's `_HTTPExporterBase.export` does: up to six tries within
     * `langfuse.timeout` seconds in all, retrying 429, 502, 503, 504 and connection errors after
     * 2^n seconds (±20 %) or what Retry-After asks, and giving up once the wait would pass the
     * deadline. A batch that still fails is logged and dropped, so the next batch still goes out.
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
            $this->sendWithRetries($payload);
        } catch (Throwable $exception) {
            // A lost batch is never observable downstream either way, so it must not fail the app.
            Log::error('Failed to export span batch code: None.', ExceptionContext::of($exception));
            $this->pause->pause();
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendWithRetries(array $payload): void
    {
        $timeout = Settings::number('langfuse.timeout', 5.0, 0.1, 300.0);
        $deadline = self::now() + $timeout;

        for ($retry = 0; $retry < self::MAX_RETRIES; $retry++) {
            $backoff = 2 ** $retry * (1 - self::JITTER + self::random() * 2 * self::JITTER);
            $status = null;

            try {
                // Guzzle reads a zero timeout as none at all, so the floor is a millisecond.
                $response = $this->connector->send(new ExportTracesRequest($payload, max($deadline - self::now(), 0.001)));
                $status = $response->status();
                Settings::debug('Langfuse export sent.', ['status' => $status]);

                if ($status >= 200 && $status < 400) {
                    return;
                }

                $reason = $response->getPsrResponse()->getReasonPhrase();
                $retryable = in_array($status, self::RETRYABLE_STATUSES, true);
                $retryAfter = $retryable ? self::retryAfter($response) : null;
                $backoff = $retryAfter ?? $backoff;
            } catch (FatalRequestException $exception) {
                $reason = $exception::class;
                $retryable = true;
            }

            if (! $retryable) {
                Log::error("Failed to export span batch code: {$status}, reason: {$reason}");

                // A 400 or 413 is this batch's fault, not Langfuse's health, so the next one still goes.
                if (! in_array($status, [400, 413], true)) {
                    $this->pause->pause();
                }

                return;
            }

            if ($retry + 1 === self::MAX_RETRIES || $backoff > $deadline - self::now()) {
                Log::error('Failed to export span batch due to timeout, max retries or shutdown.');
                $this->pause->pause();

                return;
            }

            Log::warning(sprintf('Transient error %s encountered while exporting span batch, retrying in %.2fs.', $reason, $backoff));
            Sleep::usleep((int) round($backoff * 1_000_000));
        }
    }

    /**
     * OpenTelemetry's `_extract_retry_after`: seconds, or an HTTP date.
     */
    private static function retryAfter(Response $response): float|null
    {
        $value = $response->header('retry-after');

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (is_numeric($value)) {
            return is_finite((float) $value) ? max((float) $value, 0.0) : null;
        }

        $date = strtotime($value);

        return $date === false ? null : max($date - self::now(), 0.0);
    }

    /**
     * The clock Sleep::fake() advances, so tests see the deadline pass.
     */
    private static function now(): float
    {
        return (float) Date::now()->format('U.u');
    }

    private static function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }
}
