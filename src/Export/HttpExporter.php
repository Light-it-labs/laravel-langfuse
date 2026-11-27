<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\CreateScoresRequest;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Support\Settings;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Response;
use Throwable;

/**
 * Sends ended observations to Langfuse's OTLP endpoint in the calling process, one request per
 * batch that fits the request cap. Each batch is retried as OpenTelemetry's OTLP HTTP exporter
 * retries it for the Python SDK; after a batch finally fails, the export pause takes over.
 *
 * Scores go to `POST /api/public/scores`, retried as the Python SDK's score consumer retries them.
 */
final readonly class HttpExporter implements Exporter, ScoreExporter
{
    private const int MAX_RETRIES = 6;

    private const int SCORE_TRIES = 3;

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
            Log::error('Failed to export span batch code: None, reason: ' . $exception->getMessage());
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
                $reason = $exception->getMessage();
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

    public function exportScores(array $scores): void
    {
        foreach (ScoreBatches::batches($scores) as $batch) {
            $this->sendScores($batch);
        }
    }

    /**
     * Sends one batch of scores as the Python SDK's `ScoreConsumer._upload_batch` does: up to three
     * tries, retrying connection errors, 429 and 5xx after an exponential wait with full jitter
     * (up to 1 s, then 2 s). Unlike spans, a batch is tried even while exports are paused, since a
     * score is often the only record of a user's feedback. Every try shares `langfuse.timeout`, so
     * a slow Langfuse can't hold the process longer than spans would.
     *
     * Returns false only when Langfuse could not be reached or kept failing, so a queued job can
     * try again later; a 207 or another 4xx is logged and counts as done, as in Python.
     *
     * @param list<array<string, mixed>> $batch
     */
    public function sendScores(array $batch): bool
    {
        if ($batch === []) {
            return true;
        }

        try {
            return $this->sendScoresWithRetries($batch);
        } catch (Throwable $exception) {
            Log::error(sprintf('API error: Failed to send %d scores to Langfuse. Scores will be dropped. Error: %s', count($batch), $exception->getMessage()));

            return true;
        }
    }

    /**
     * @param list<array<string, mixed>> $batch
     */
    private function sendScoresWithRetries(array $batch): bool
    {
        $deadline = self::now() + Settings::number('langfuse.timeout', 5.0, 0.1, 300.0);
        Settings::debug('Langfuse scores queued for export.', ['count' => count($batch)]);

        for ($try = 1; ; $try++) {
            try {
                $response = $this->connector->send(new CreateScoresRequest($batch, max($deadline - self::now(), 0.001)));
                $status = $response->status();
                Settings::debug('Langfuse score export sent.', ['status' => $status]);

                if ($status >= 200 && $status < 300) {
                    self::reportPartialSuccess($response, count($batch));

                    return true;
                }

                $error = "code: {$status}, reason: {$response->getPsrResponse()->getReasonPhrase()}";
                $retryable = $status >= 500 || $status === 429;
            } catch (FatalRequestException $exception) {
                $error = $exception->getMessage();
                $retryable = true;
            }

            if (! $retryable) {
                Log::error(sprintf('API error: Langfuse rejected %d scores (%s). Rejected scores are not retried.', count($batch), $error));

                return true;
            }

            $wait = self::random() * 2 ** ($try - 1);

            if ($try >= self::SCORE_TRIES || $wait > $deadline - self::now()) {
                Log::error(sprintf('API error: Failed to send %d scores to Langfuse. Error: %s', count($batch), $error));
                $this->pause->pause();

                return false;
            }

            Sleep::usleep((int) round($wait * 1_000_000));
        }
    }

    /**
     * A 207 names how many scores Langfuse took. Its messages are validation errors that quote
     * field paths and types, never values.
     */
    private static function reportPartialSuccess(Response $response, int $sent): void
    {
        if ($response->status() !== 207) {
            return;
        }

        $body = $response->json();
        $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
        $messages = array_map(static fn (mixed $error): string => is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '', $errors);

        Log::error(sprintf(
            'API error: Langfuse accepted %s and rejected %s of %d scores. Rejected scores are not retried. Errors: %s',
            is_scalar($body['accepted'] ?? null) ? (string) $body['accepted'] : '?',
            is_scalar($body['rejected'] ?? null) ? (string) $body['rejected'] : '?',
            $sent,
            implode('; ', $messages),
        ));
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
