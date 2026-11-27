<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\CreateScoresRequest;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Support\Settings;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Throwable;

/**
 * Sends ended observations to Langfuse's OTLP endpoint in the calling process, one request per
 * batch that fits the request cap. Each batch is retried as OpenTelemetry's OTLP HTTP exporter
 * retries it for the Python SDK; after a batch finally fails, the export pause takes over.
 *
 * Scores go to `POST /api/public/scores`, retried as the Python SDK's score consumer retries them.
 * The span pause doesn't apply to them, and a failed score batch doesn't pause span exports.
 */
final readonly class HttpExporter implements Exporter, ScoreExporter, ScoreBatchSender
{
    /**
     * Guzzle reads a zero timeout as none at all.
     */
    private const float MIN_REQUEST_TIMEOUT_SECONDS = 0.001;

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
            $outcome = $this->sendWithRetries(
                RetryPolicy::spans(),
                static fn (float $timeout): Request => new ExportTracesRequest($payload, $timeout),
                static function (string $reason, float $backoff): void {
                    Log::warning(sprintf('Transient error %s encountered while exporting span batch, retrying in %.2fs.', $reason, $backoff));
                },
            );
        } catch (Throwable $exception) {
            // A lost batch is never observable downstream either way, so it must not fail the app.
            Log::error('Failed to export span batch code: None, reason: ' . $exception->getMessage());
            $this->pause->pause();

            return;
        }

        if ($outcome->delivered) {
            return;
        }

        if ($outcome->retryable) {
            Log::error('Failed to export span batch due to timeout, max retries or shutdown.');
            $this->pause->pause();

            return;
        }

        Log::error("Failed to export span batch code: {$outcome->status}, reason: {$outcome->reason}");

        // A 400 or 413 is this batch's fault, not Langfuse's health, so the next one still goes.
        if (! in_array($outcome->status, [400, 413], true)) {
            $this->pause->pause();
        }
    }

    /**
     * Stops at the first batch Langfuse can't take, so an outage costs a flush one timeout rather
     * than one per batch.
     */
    public function exportScores(array $scores): void
    {
        $batches = ScoreBatches::batches($scores);

        foreach ($batches as $index => $batch) {
            if ($this->sendScores($batch)) {
                continue;
            }

            $dropped = array_sum(array_map(count(...), array_slice($batches, $index + 1)));

            if ($dropped > 0) {
                Log::error("API error: Langfuse could not be reached; {$dropped} more scores from this flush will be dropped.");
            }

            return;
        }
    }

    /**
     * Up to three tries within `langfuse.timeout`, retrying connection errors, 429 and 5xx after
     * up to 1 s, then up to 2 s. A 207 or another 4xx is logged and counts as done: Langfuse won't
     * take those scores on a retry either.
     */
    public function sendScores(array $batch): bool
    {
        if ($batch === []) {
            return true;
        }

        Settings::debug('Langfuse scores queued for export.', ['count' => count($batch)]);

        try {
            $outcome = $this->sendWithRetries(
                RetryPolicy::scores(),
                static fn (float $timeout): Request => new CreateScoresRequest($batch, $timeout),
            );
        } catch (Throwable $exception) {
            Log::error(sprintf('API error: Failed to send %d scores to Langfuse. Error: %s', count($batch), $exception->getMessage()));

            return false;
        }

        if ($outcome->response !== null) {
            self::reportPartialSuccess($outcome->response, count($batch));
        }

        if ($outcome->delivered) {
            return true;
        }

        if ($outcome->retryable) {
            Log::error(sprintf('API error: Failed to send %d scores to Langfuse. Error: %s', count($batch), $outcome->reason));

            return false;
        }

        Log::error(sprintf('API error: Langfuse rejected %d scores (code: %d, reason: %s). Rejected scores are not retried.', count($batch), $outcome->status, $outcome->reason));

        return true;
    }

    /**
     * Tries the request until it succeeds, fails in a way no retry would change, runs out of tries,
     * or the next wait would pass `langfuse.timeout`. Each try gets only what is left of it.
     *
     * @param Closure(float): Request $request
     * @param (Closure(string, float): void)|null $onRetry
     */
    private function sendWithRetries(RetryPolicy $policy, Closure $request, Closure|null $onRetry = null): SendOutcome
    {
        $deadline = self::now() + Settings::timeout();

        for ($retry = 0; ; $retry++) {
            $backoff = $policy->backoff($retry);
            $status = null;

            try {
                $response = $this->connector->send($request(max($deadline - self::now(), self::MIN_REQUEST_TIMEOUT_SECONDS)));
                $status = $response->status();
                Settings::debug('Langfuse export sent.', ['status' => $status]);

                if ($policy->isSuccess($status)) {
                    return SendOutcome::delivered($response);
                }

                $reason = $response->getPsrResponse()->getReasonPhrase();

                if (! $policy->isRetryable($status)) {
                    return SendOutcome::rejected($status, $reason);
                }

                if ($policy->honoursRetryAfter) {
                    $backoff = self::retryAfter($response) ?? $backoff;
                }
            } catch (FatalRequestException $exception) {
                $reason = $exception->getMessage();
            }

            if ($retry + 1 >= $policy->maxTries || $backoff > $deadline - self::now()) {
                return SendOutcome::gaveUp($status, $status === null ? $reason : "code: {$status}, reason: {$reason}");
            }

            if ($onRetry !== null) {
                $onRetry($reason, $backoff);
            }

            Sleep::usleep((int) round($backoff * 1_000_000));
        }
    }

    /**
     * A 207 says how many scores Langfuse took. Python also logs the server's error messages; they
     * are left out here, as they can quote what was sent.
     */
    private static function reportPartialSuccess(Response $response, int $sent): void
    {
        if ($response->status() !== 207) {
            return;
        }

        try {
            $body = $response->json();
        } catch (Throwable) {
            $body = [];
        }

        Log::error(sprintf(
            'API error: Langfuse accepted %s and rejected %s of %d scores. Rejected scores are not retried.',
            is_scalar($body['accepted'] ?? null) ? (string) $body['accepted'] : '?',
            is_scalar($body['rejected'] ?? null) ? (string) $body['rejected'] : '?',
            $sent,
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
}
