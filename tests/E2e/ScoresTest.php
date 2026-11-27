<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Tests\E2e\Support\LangfuseApi;
use Lightit\Langfuse\Tracing\Observation;

/**
 * Ports of the score cases in the Python SDK 5.0.2's `tests/e2e/test_core_sdk.py`, against the
 * local Langfuse, read back from `/api/public/v3/scores` as its `wait_for_scores` does.
 */

/**
 * @return array<string, mixed> the only score matching the filter
 */
function onlyScore(LangfuseApi $api, array $filter, \Closure|null $ready = null): array
{
    $rows = $api->scores($filter, 1, $ready);

    expect($rows)->toHaveCount(1);

    return $rows[0];
}

beforeEach(function (): void {
    if (getenv('LANGFUSE_E2E') !== '1') {
        $this->markTestSkipped('Set LANGFUSE_E2E=1 with docker/langfuse running.');
    }

    $this->api = LangfuseApi::fromEnv();

    if (! $this->api->isReachable()) {
        $this->fail("Langfuse is not reachable at {$this->api->host()}; start docker/langfuse first.");
    }

    Config::set('langfuse.host', $this->api->host());
    Config::set('langfuse.public_key', $this->api->publicKey());
    Config::set('langfuse.secret_key', $this->api->secretKey());
    Config::set('langfuse.environment', 'e2e');
    app()->forgetScopedInstances();
});

it('creates a session score', function (): void {
    $sessionId = 'e2e-session-' . Str::lower(Str::random(12));
    $scoreId = (string) Str::uuid();

    Langfuse::createScore(name: 'this-is-a-score', value: 1, sessionId: $sessionId, scoreId: $scoreId);
    Langfuse::flush();

    $score = onlyScore($this->api, ['sessionId' => $sessionId]);
    expect($score['id'])->toBe($scoreId)
        ->and($score['value'])->toBe(1)
        ->and($score['dataType'])->toBe('NUMERIC')
        ->and($score['subject'])->toBe(['kind' => 'session', 'id' => $sessionId])
        ->and($score['environment'])->toBe('e2e');
});

it('creates a numeric, boolean, categorical and text score', function (int|string $value, string|null $dataType, string $readBackType, mixed $readBackValue): void {
    $traceId = Langfuse::createTraceId();
    $scoreId = (string) Str::uuid();

    Langfuse::createScore(name: 'this-is-a-score', value: $value, traceId: $traceId, scoreId: $scoreId, dataType: $dataType);
    Langfuse::startObservation('yet another child', as: 'generation', traceId: $traceId)->end();
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => $traceId, 'name' => 'this-is-a-score']);
    expect($score['id'])->toBe($scoreId)
        ->and($score['dataType'])->toBe($readBackType)
        ->and($score['value'])->toBe($readBackValue);
})->with([
    'numeric' => [1, null, 'NUMERIC', 1],
    'boolean' => [1, 'BOOLEAN', 'BOOLEAN', true],
    'categorical' => ['high score', null, 'CATEGORICAL', 'high score'],
    'text' => ['This is a detailed text evaluation of the output quality.', 'TEXT', 'TEXT', 'This is a detailed text evaluation of the output quality.'],
]);

it('keeps a custom timestamp', function (): void {
    $traceId = Langfuse::createTraceId();
    $timestamp = CarbonImmutable::now('UTC')->subHour();

    Langfuse::createScore(name: 'custom-timestamp-score', value: 0.85, traceId: $traceId, dataType: 'NUMERIC', timestamp: $timestamp);
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => $traceId]);
    expect($score['value'])->toBe(0.85)
        ->and(abs(CarbonImmutable::parse($score['timestamp'])->diffInMilliseconds($timestamp)))->toBeLessThan(1000.0);
});

it('scores the current trace, with a comment', function (): void {
    $traceId = Langfuse::startAsCurrentObservation('test-span', function (): string|null {
        Langfuse::scoreCurrentTrace(name: 'valuation', value: 0.5, comment: 'This is a comment');

        return Langfuse::currentTraceId();
    });
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => (string) $traceId, 'name' => 'valuation']);
    expect($score)->toMatchArray([
        'value' => 0.5,
        'comment' => 'This is a comment',
        'dataType' => 'NUMERIC',
        'subject' => ['kind' => 'trace', 'id' => $traceId],
    ]);
});

it('scores the trace from an observation', function (): void {
    $traceId = Langfuse::startAsCurrentObservation('test-span', function (Observation $span): string {
        $span->scoreTrace(name: 'valuation', value: 0.5, comment: 'This is a comment');

        return $span->traceId;
    });
    Langfuse::flush();

    expect(onlyScore($this->api, ['traceId' => $traceId, 'name' => 'valuation'])['subject'])->toBe(['kind' => 'trace', 'id' => $traceId]);
});

it('scores a nested observation', function (): void {
    [$traceId, $childId] = Langfuse::startAsCurrentObservation('parent-span', function (Observation $parent): array {
        $child = Langfuse::startObservation('span');
        $child->score(name: 'valuation', value: 0.5, comment: 'This is a comment');
        $child->end();

        return [$parent->traceId, $child->id];
    });
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => $traceId, 'name' => 'valuation']);
    expect($score['comment'])->toBe('This is a comment')
        ->and($score['subject'])->toBe(['kind' => 'observation', 'id' => $childId, 'traceId' => $traceId]);
});

it('scores an observation by id through createScore', function (): void {
    $span = Langfuse::startObservation('span', input: ['key' => 'value'], metadata: ['interface' => 'whatsapp']);

    Langfuse::createScore(name: 'valuation', value: 1, traceId: $span->traceId, observationId: $span->id, comment: 'This is a comment');
    $span->end();
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => $span->traceId, 'observationId' => $span->id]);
    expect($score)->toMatchArray(['name' => 'valuation', 'value' => 1, 'comment' => 'This is a comment'])
        ->and($score['subject']['kind'])->toBe('observation');
});

it('does not throw on a score Langfuse rejects', function (): void {
    $traceId = Langfuse::startAsCurrentObservation('test-span', fn (Observation $span): string => $span->traceId);

    Langfuse::createScore(name: 'this-is-a-score', value: -1, traceId: $traceId, scoreId: (string) Str::uuid(), dataType: 'BOOLEAN');

    expect(fn () => Langfuse::flush())->not->toThrow(\Throwable::class);
});

it('updates a score sent again with the same id instead of adding one', function (): void {
    $traceId = OtelIds::traceId();
    $scoreId = OtelIds::spanId();

    Langfuse::createScore(name: 'upserted', value: 0.1, traceId: $traceId, scoreId: $scoreId, comment: 'first');
    Langfuse::flush();
    onlyScore($this->api, ['traceId' => $traceId]);

    Langfuse::createScore(name: 'upserted', value: 0.9, traceId: $traceId, scoreId: $scoreId, comment: 'second');
    Langfuse::flush();

    $score = onlyScore($this->api, ['traceId' => $traceId], fn (array $rows): bool => $rows[0]['value'] === 0.9);
    expect($score)->toMatchArray(['id' => $scoreId, 'comment' => 'second']);
});
