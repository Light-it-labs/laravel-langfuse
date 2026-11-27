<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e;

use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\ScoreExporter;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Testing\RecordedObservation;
use Lightit\Langfuse\Testing\RecordedScore;
use Lightit\Langfuse\Tests\E2e\Support\LangfuseApi;
use Lightit\Langfuse\Tests\E2e\Support\ScenarioRunner;
use Lightit\Langfuse\Tests\E2e\Support\TeeExporter;
use Lightit\Langfuse\Tracing\Tracer;

/**
 * F6: the fake's decoded shape must match what Langfuse reads back for the same observations and
 * scores, so the fake can't drift from the server it stands in for. Each scenario goes through the
 * real tracer and HTTP export once, and both sides are compared observation by observation and
 * score by score.
 */

/**
 * Lists stay as they are; maps are key-sorted, because Langfuse returns metadata keys in its own
 * order.
 */
function sortedKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(sortedKeys(...), $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/**
 * @param array<string, mixed> $observation
 *
 * @return array<string, mixed>
 */
function comparable(array $observation): array
{
    foreach (['startTime', 'endTime', 'completionStartTime'] as $time) {
        $observation[$time] = LangfuseApi::milliseconds($observation[$time]);
    }

    return sortedKeys($observation);
}

/**
 * The prompt `"prompt": true` nodes link: the one the Python differential run created, else a
 * fresh version made here.
 *
 * @return array{name: string, version: int}
 */
function e2ePrompt(LangfuseApi $api): array
{
    static $prompt = null;

    $name = getenv('LANGFUSE_E2E_PROMPT_NAME');
    $version = getenv('LANGFUSE_E2E_PROMPT_VERSION');

    if (is_string($name) && $name !== '' && is_numeric($version)) {
        return ['name' => $name, 'version' => (int) $version];
    }

    return $prompt ??= $api->createPrompt('e2e/parity-prompt');
}

/**
 * Records each scenario's trace id for `python/diff.py` when the differential run asks for it.
 */
function recordTraceId(string $scenario, string $traceId): void
{
    $path = getenv('LANGFUSE_E2E_TRACE_IDS');

    if (! is_string($path) || $path === '') {
        return;
    }

    $ids = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    $ids[$scenario] = $traceId;
    file_put_contents($path, json_encode($ids, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

beforeEach(function (): void {
    if (getenv('LANGFUSE_E2E') !== '1') {
        $this->markTestSkipped('Set LANGFUSE_E2E=1 with docker/langfuse running.');
    }

    $this->api = LangfuseApi::fromEnv();

    if (! $this->api->isReachable()) {
        $this->fail("Langfuse is not reachable at {$this->api->host()}; start docker/langfuse first.");
    }

    Config::set('app.name', 'laravel-langfuse-e2e');
    Config::set('langfuse.host', $this->api->host());
    Config::set('langfuse.public_key', $this->api->publicKey());
    Config::set('langfuse.secret_key', $this->api->secretKey());
    Config::set('langfuse.environment', 'e2e');
    Config::set('langfuse.flush_at', 10_000);

    $this->fake = LangfuseFake::install();
    $tee = new TeeExporter($this->fake, app(HttpExporter::class));
    app()->instance(Exporter::class, $tee);
    app()->instance(ScoreExporter::class, $tee);
    // A new unit of work: the tracer and the scoped listener that holds it start fresh together.
    app()->forgetScopedInstances();

    /**
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>} the fake's and the read-back's observations by id
     */
    $this->replay = function (string $name): array {
        $traceId = (new ScenarioRunner(app(Tracer::class), e2ePrompt($this->api)))->run(ScenarioRunner::scenario($name));
        recordTraceId($name, $traceId);

        $recorded = $this->fake->observations(fn (RecordedObservation $o): bool => $o->traceId === $traceId);
        $rows = $this->api->observations($traceId, $recorded->count());

        $fake = $recorded->mapWithKeys(fn (RecordedObservation $o): array => [$o->id => comparable($o->toArray())])->all();
        $readBack = [];

        foreach ($rows as $row) {
            $readBack[$row['id']] = comparable(LangfuseApi::normalise($row));
        }

        $this->rows = collect($rows)->keyBy('id');

        return [$fake, $readBack];
    };
});

it('decodes each scenario exactly as Langfuse reads it back', function (string $scenario): void {
    [$fake, $readBack] = ($this->replay)($scenario);

    expect(array_keys($readBack))->toEqualCanonicalizing(array_keys($fake));

    foreach ($fake as $id => $recorded) {
        expect($readBack[$id])->toBe($recorded, "Observation {$recorded['name']} ({$id}) differs from its read-back.");
    }

    $expectedScores = ScenarioRunner::scoreCount(ScenarioRunner::scenario($scenario));

    if ($expectedScores === 0) {
        return;
    }

    $traceId = $this->rows->first()['traceId'];
    $fakeScores = $this->fake->scores(fn (RecordedScore $score): bool => $score->traceId === $traceId)
        ->mapWithKeys(fn (RecordedScore $score): array => [$score->id => sortedKeys($score->toArray())])
        ->all();
    $readBackScores = [];

    foreach ($this->api->scores(['traceId' => $traceId], $expectedScores) as $row) {
        $readBackScores[$row['id']] = sortedKeys(LangfuseApi::normaliseScore($row));
    }

    expect($fakeScores)->toHaveCount($expectedScores)
        ->and(array_keys($readBackScores))->toEqualCanonicalizing(array_keys($fakeScores));

    foreach ($fakeScores as $id => $recorded) {
        expect($readBackScores[$id])->toBe($recorded, "Score {$recorded['name']} ({$id}) differs from its read-back.");
    }
})->with(array_column(ScenarioRunner::scenarios(), 'name'));

it('lets Langfuse price usage for known models and keep a given total', function (): void {
    ($this->replay)('usage-cost');

    $byName = $this->rows->keyBy('name');

    expect($byName['priced']['totalCost'])->toBeGreaterThan(0)
        ->and($byName['priced']['costDetails'])->toHaveKeys(['input', 'output', 'total'])
        ->and($byName['priced']['completionStartTime'])->not->toBeNull()
        ->and($byName['cached']['totalCost'])->toBeGreaterThan(0)
        ->and($byName['cached']['costDetails'])->toHaveKey('input_cache_read')
        ->and($byName['unknown-model']['totalCost'])->toBeNull()
        ->and($byName['unknown-model']['usageDetails']['total'])->toBe(99);
});

it('links a generation to its prompt', function (): void {
    ($this->replay)('prompt-link');

    $prompted = $this->rows->firstWhere('name', 'prompted');
    $prompt = e2ePrompt($this->api);

    expect($prompted['promptName'])->toBe($prompt['name'])
        ->and($prompted['promptVersion'])->toBe($prompt['version'])
        ->and($prompted['promptId'])->not->toBe('');
});

it('stamps propagated attributes on every observation and files the trace under its name', function (): void {
    ($this->replay)('propagated');

    foreach ($this->rows as $row) {
        expect($row)->toMatchArray([
            'userId' => 'user-[PATIENT]',
            'sessionId' => 'conversation-42',
            'traceName' => 'propagated-reply',
            'environment' => 'e2e',
        ])->and($row['tags'])->toEqualCanonicalizing(['support', 'e2e']);
    }
});
