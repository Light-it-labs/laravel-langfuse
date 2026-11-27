<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Lightit\Langfuse\Testing\ReadBack;
use RuntimeException;

/**
 * Reads traces back from the local Langfuse the way the Python SDK's e2e suite does
 * (`tests/support/utils.py`): `/api/public/v2/observations` by trace id, every page, polled until
 * the expected observations are in, keeping the latest row per id.
 */
final readonly class LangfuseApi
{
    public const FIELDS = 'core,basic,time,io,metadata,model,usage,prompt,metrics,trace_context';

    /**
     * Metadata keys the server adds itself: the instrumentation scope, the resource, and for a
     * scope that isn't `langfuse-sdk`, a copy of every span attribute.
     */
    private const SERVER_METADATA_PREFIXES = ['scope.', 'resourceAttributes.', 'attributes.'];

    public function __construct(
        private string $host,
        private string $publicKey,
        private string $secretKey,
        private float $timeoutSeconds = 60.0,
        private float $intervalSeconds = 0.5,
    ) {
    }

    public static function fromEnv(): self
    {
        return new self(
            host: rtrim((string) (getenv('LANGFUSE_E2E_HOST') ?: 'http://localhost:3000'), '/'),
            publicKey: (string) (getenv('LANGFUSE_E2E_PUBLIC_KEY') ?: 'pk-lf-local-pilot'),
            secretKey: (string) (getenv('LANGFUSE_E2E_SECRET_KEY') ?: 'sk-lf-local-pilot'),
        );
    }

    public function host(): string
    {
        return $this->host;
    }

    public function publicKey(): string
    {
        return $this->publicKey;
    }

    public function secretKey(): string
    {
        return $this->secretKey;
    }

    public function isReachable(): bool
    {
        try {
            return $this->client()->timeout(3)->get('/api/public/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return list<array<string, mixed>> the latest row per observation, in start order
     */
    public function observations(string $traceId, int $expected): array
    {
        $deadline = microtime(true) + $this->timeoutSeconds;
        $rows = [];

        while (true) {
            $rows = $this->fetch($traceId);
            $roots = array_filter($rows, static fn (array $row): bool => ($row['isRootObservation'] ?? false) === true);

            if (count($rows) >= $expected && count($roots) === 1) {
                return $rows;
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(sprintf(
                    'Trace %s read back %d of %d observations within %.0f s.',
                    $traceId,
                    count($rows),
                    $expected,
                    $this->timeoutSeconds,
                ));
            }

            usleep((int) ($this->intervalSeconds * 1_000_000));
        }
    }

    /**
     * Scores read back from `/api/public/v3/scores`, as the Python SDK's `wait_for_scores` polls
     * them, until at least `$expected` match and `$ready` (if given) accepts them. Without the
     * `details` field group the endpoint leaves out the comment and metadata.
     *
     * @param array<string, string> $filter e.g. `['traceId' => ...]` or `['sessionId' => ...]`
     * @param (\Closure(list<array<string, mixed>>): bool)|null $ready
     *
     * @return list<array<string, mixed>>
     */
    public function scores(array $filter, int $expected, \Closure|null $ready = null): array
    {
        $deadline = microtime(true) + $this->timeoutSeconds;

        while (true) {
            $body = self::decode($this->client()->get('/api/public/v3/scores', [
                ...$filter,
                'fields' => 'core,details,subject',
                'limit' => 100,
            ])->throw()->body());
            $rows = array_values($body['data'] ?? []);

            if (count($rows) >= $expected && ($ready === null || $ready($rows))) {
                return $rows;
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(sprintf('Read back %d of %d scores for %s within %.0f s.', count($rows), $expected, json_encode($filter), $this->timeoutSeconds));
            }

            usleep((int) ($this->intervalSeconds * 1_000_000));
        }
    }

    /**
     * A v3 score row in `RecordedScore::toArray()`'s shape: server bookkeeping dropped, the
     * timestamp at millisecond precision.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function normaliseScore(array $row): array
    {
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'value' => $row['value'],
            'dataType' => $row['dataType'],
            'comment' => $row['comment'] ?? null,
            'configId' => $row['configId'] ?? null,
            'metadata' => $row['metadata'] ?? [],
            'environment' => $row['environment'],
            'subject' => $row['subject'],
            'timestamp' => self::milliseconds($row['timestamp']),
        ];
    }

    /**
     * Creates a new version of a synthetic text prompt and returns what links to it.
     *
     * @return array{name: string, version: int}
     */
    public function createPrompt(string $name): array
    {
        $response = $this->client()->post('/api/public/v2/prompts', [
            'name' => $name,
            'type' => 'text',
            'prompt' => 'You are a synthetic support agent for {{product}}.',
            'labels' => ['e2e'],
        ])->throw();

        $body = self::decode($response->body());

        return ['name' => $name, 'version' => (int) $body['version']];
    }

    /**
     * A read-back row in `RecordedObservation::toArray()`'s shape, after the Python harness's
     * normalisation: blanks become null, input and output parse only when they look like JSON,
     * and server-added metadata keys are dropped.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function normalise(array $row): array
    {
        $blank = static fn (mixed $value): mixed => $value === '' ? null : $value;
        $content = static fn (mixed $value): mixed => is_string($value) ? ReadBack::content($value) : $value;

        $metadata = array_filter(
            is_array($row['metadata'] ?? null) ? $row['metadata'] : [],
            static function (string $key): bool {
                foreach (self::SERVER_METADATA_PREFIXES as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        return false;
                    }
                }

                return true;
            },
            ARRAY_FILTER_USE_KEY,
        );

        return [
            'id' => $row['id'],
            'traceId' => $row['traceId'],
            'parentId' => $row['parentObservationId'] ?? null,
            'name' => $row['name'],
            'type' => strtolower((string) $row['type']),
            'level' => $row['level'],
            'statusMessage' => $blank($row['statusMessage'] ?? null),
            'input' => $content($row['input'] ?? null),
            'output' => $content($row['output'] ?? null),
            'metadata' => $metadata,
            'model' => $blank($row['model'] ?? null),
            'modelParameters' => $row['modelParameters'] ?? [],
            'usageDetails' => $row['usageDetails'] ?? [],
            'promptName' => $blank($row['promptName'] ?? null),
            'promptVersion' => $row['promptVersion'] ?? null,
            'userId' => $blank($row['userId'] ?? null),
            'sessionId' => $blank($row['sessionId'] ?? null),
            'tags' => $row['tags'] ?? [],
            'version' => $blank($row['version'] ?? null),
            'environment' => $row['environment'],
            'release' => $blank($row['release'] ?? null),
            'traceName' => $blank($row['traceName'] ?? null),
            'public' => $row['public'] ?? false,
            'startTime' => self::milliseconds($row['startTime'] ?? null),
            'endTime' => self::milliseconds($row['endTime'] ?? null),
            'completionStartTime' => self::milliseconds($row['completionStartTime'] ?? null),
        ];
    }

    /**
     * Langfuse keeps milliseconds, so recorded timestamps compare at that precision.
     */
    public static function milliseconds(mixed $time): string|null
    {
        return is_string($time) ? CarbonImmutable::parse($time, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z') : null;
    }

    /**
     * 4.59.0 returns a string containing a backslash without escaping it, which is invalid JSON, so
     * a strict parse that fails is retried with every backslash that doesn't start a valid escape
     * doubled.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $body): array
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            $repaired = (string) preg_replace('/\\\\(?!["\\\\\/bfnrtu])/', '\\\\\\\\', $body);
            $decoded = json_decode($repaired, true, flags: JSON_THROW_ON_ERROR);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Langfuse returned a non-object body.');
        }

        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetch(string $traceId): array
    {
        $latest = [];
        $cursor = null;

        do {
            $response = $this->client()->get('/api/public/v2/observations', array_filter([
                'traceId' => $traceId,
                'fields' => self::FIELDS,
                'limit' => 1000,
                'cursor' => $cursor,
            ]));

            if ($response->status() === 404) {
                return [];
            }

            $body = self::decode($response->throw()->body());

            foreach ($body['data'] ?? [] as $row) {
                $known = $latest[$row['id']] ?? null;

                if ($known === null || strcmp((string) $row['updatedAt'], (string) $known['updatedAt']) >= 0) {
                    $latest[$row['id']] = $row;
                }
            }

            $cursor = $body['meta']['cursor'] ?? null;
        } while (is_string($cursor) && $cursor !== '' && ($body['data'] ?? []) !== []);

        $rows = array_values($latest);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['startTime'], (string) $b['startTime']));

        return $rows;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->host)
            ->withBasicAuth($this->publicKey, $this->secretKey)
            ->acceptJson()
            ->timeout(10);
    }
}
