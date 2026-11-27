<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e\Support;

use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use RuntimeException;

/**
 * Replays a scenario from `scenarios.json` through the real tracer, the same way
 * `python/run_scenarios.py` replays it through the Python SDK.
 */
final readonly class ScenarioRunner
{
    /**
     * @param array{name: string, version: int}|null $prompt the prompt a `"prompt": true` node links
     */
    public function __construct(
        private Tracer $tracer,
        private array|null $prompt = null,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function scenarios(): array
    {
        $decoded = self::arrays(json_decode((string) file_get_contents(__DIR__ . '/../scenarios.json'), flags: JSON_THROW_ON_ERROR));

        return $decoded['scenarios'];
    }

    /**
     * JSON objects as arrays, except an empty one, which stays an object so it is sent as `{}`
     * the way Python sends an empty dict; an empty PHP array would go out as `[]`.
     */
    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);

            return $properties === [] ? $value : array_map(self::arrays(...), $properties);
        }

        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }

    /**
     * @return array<string, mixed>
     */
    public static function scenario(string $name): array
    {
        foreach (self::scenarios() as $scenario) {
            if ($scenario['name'] === $name) {
                return $scenario;
            }
        }

        throw new RuntimeException("No scenario named {$name}.");
    }

    /**
     * Runs the scenario and returns its trace id.
     *
     * @param array<string, mixed> $scenario
     */
    public function run(array $scenario): string
    {
        $propagate = $scenario['propagate'] ?? null;
        // A root joining a trace started elsewhere, under a parent this run never exports.
        $placement = ($scenario['trace_context'] ?? null) === 'with-parent'
            ? ['traceId' => OtelIds::traceId(), 'parentObservationId' => OtelIds::spanId()]
            : [];

        if ($propagate === null) {
            return $this->node($scenario['root'], $placement)->traceId;
        }

        return $this->tracer->propagate(
            PropagatedAttributes::make(
                userId: $propagate['user_id'] ?? null,
                sessionId: $propagate['session_id'] ?? null,
                tags: $propagate['tags'] ?? [],
                metadata: $propagate['metadata'] ?? [],
                version: $propagate['version'] ?? null,
                traceName: $propagate['trace_name'] ?? null,
                environment: $propagate['environment'] ?? null,
            ),
            fn (): string => $this->node($scenario['root'], $placement)->traceId,
        );
    }

    /**
     * `"trace": true` scores the whole trace, as `span.score_trace` does; otherwise the observation.
     *
     * @param array<string, mixed> $score
     */
    private function score(Observation $observation, array $score): void
    {
        $arguments = [
            'name' => $score['name'],
            'value' => $score['value'],
            'dataType' => $score['data_type'] ?? null,
            'comment' => $score['comment'] ?? null,
            'metadata' => $score['metadata'] ?? null,
        ];

        ($score['trace'] ?? false) === true
            ? $observation->scoreTrace(...$arguments)
            : $observation->score(...$arguments);
    }

    /**
     * The scores a scenario creates.
     *
     * @param array<string, mixed> $scenario
     */
    public static function scoreCount(array $scenario): int
    {
        $count = static function (array $node) use (&$count): int {
            return count($node['scores'] ?? []) + array_sum(array_map($count, $node['children'] ?? []));
        };

        return $count($scenario['root']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array{traceId?: string, parentObservationId?: string} $placement
     */
    private function node(array $node, array $placement = []): Observation
    {
        $type = ObservationType::from($node['type']);
        $linked = ($node['prompt'] ?? false) === true && $this->prompt !== null;

        $observation = $this->tracer->startObservation(
            name: $node['name'],
            as: $type,
            traceId: $placement['traceId'] ?? null,
            parentObservationId: $placement['parentObservationId'] ?? null,
            input: $node['input'] ?? null,
            metadata: $node['metadata'] ?? null,
            version: $node['version'] ?? null,
            model: $node['model'] ?? null,
            modelParameters: $node['model_parameters'] ?? null,
            promptName: $linked ? $this->prompt['name'] : null,
            promptVersion: $linked ? $this->prompt['version'] : null,
        );

        if (($node['public'] ?? false) === true) {
            $observation->setTraceAsPublic();
        }

        if (($node['completion_start'] ?? false) === true) {
            $observation->update(completionStartTime: OtelTimestamp::now());
        }

        $this->tracer->withActive($observation, function () use ($node): void {
            foreach ($node['children'] ?? [] as $child) {
                // Distinct start times keep sibling order unambiguous on the read-back.
                usleep(2_000);
                $this->node($child);
            }
        });

        $observation->update(
            output: $node['output'] ?? null,
            level: isset($node['level']) ? ObservationLevel::from($node['level']) : null,
            statusMessage: $node['status_message'] ?? null,
            usageDetails: $node['usage_details'] ?? null,
        );

        if (isset($node['error'])) {
            $observation->fail(new RuntimeException($node['error']));
        }

        foreach ($node['scores'] ?? [] as $score) {
            $this->score($observation, $score);
        }

        usleep(1_000);
        $observation->end();

        return $observation;
    }
}
