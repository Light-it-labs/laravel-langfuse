<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\ScoreExporter;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\Tracer;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * `Langfuse::fake()`: swaps only the exporter, the way the Python SDK's own tests use an in-memory
 * span exporter. Listeners, nesting, propagation, content capture, masking and sampling all run for
 * real, so a test proves what production would send, and nothing reaches the network.
 *
 * Every assertion flushes first, so a test never calls `flush()` itself.
 */
final class LangfuseFake implements Exporter, ScoreExporter
{
    public const NOT_ENDED_MESSAGE = 'Not ended before the request finished';

    /** @var list<RecordedObservation> */
    private array $recorded = [];

    /** @var list<RecordedScore> */
    private array $scores = [];

    private function __construct(
        private readonly Container $app,
    ) {
    }

    /**
     * Forces tracing on, with dummy keys where none are configured, and leaves content capture, the
     * mask and the sample rate as the app configures them, so a test with the default config can
     * prove that no content is sent.
     */
    public static function install(): self
    {
        $app = Container::getInstance();
        $fake = new self($app);

        Config::set('langfuse.tracing_enabled', true);

        foreach (['public_key' => 'pk-lf-fake', 'secret_key' => 'sk-lf-fake'] as $key => $dummy) {
            $configured = Config::get("langfuse.{$key}");

            if (! is_string($configured) || $configured === '') {
                Config::set("langfuse.{$key}", $dummy);
            }
        }

        $app->instance(Exporter::class, $fake);
        $app->instance(ScoreExporter::class, $fake);
        // The scoped tracer was built with the previous exporter, and may hold its observations.
        $app->forgetInstance(Tracer::class);

        return $fake;
    }

    public function export(array $spans): void
    {
        foreach ($spans as $span) {
            $this->recorded[] = RecordedObservation::fromSpan($span);
        }
    }

    public function exportScores(array $scores): void
    {
        foreach ($scores as $score) {
            $this->scores[] = RecordedScore::fromBody($score);
        }
    }

    /**
     * Ends whatever is still open the way the end of a unit of work does: at WARNING, with the
     * safety net's message, innermost first. For tests about abandoned work.
     */
    public function endOpenObservations(): self
    {
        $tracer = $this->tracer();

        foreach (array_reverse($tracer->openObservations()) as $observation) {
            $observation->update(level: ObservationLevel::Warning, statusMessage: self::NOT_ENDED_MESSAGE);
            $observation->end();
        }

        $tracer->flush();

        return $this;
    }

    /**
     * @return Collection<int, RecordedObservation> in start order
     */
    public function observations(Closure|null $filter = null): Collection
    {
        $this->tracer()->flush();

        $observations = (new Collection($this->recorded))
            ->sortBy(static fn (RecordedObservation $observation): string => $observation->startTime->format('U.u'))
            ->values();

        return $filter === null ? $observations : $observations->filter($filter)->values();
    }

    /**
     * @return Collection<int, RecordedTrace> in the order they started
     */
    public function traces(): Collection
    {
        return $this->observations()
            ->groupBy(static fn (RecordedObservation $observation): string => $observation->traceId)
            ->map(static fn (Collection $observations, string $id): RecordedTrace => new RecordedTrace($id, $observations->values()))
            ->values();
    }

    /**
     * @param (Closure(RecordedTrace): bool)|null $filter
     */
    public function assertTraced(Closure|null $filter = null, int|null $times = null): self
    {
        $traces = $this->traces();
        $matching = $filter === null ? $traces : $traces->filter($filter);

        if ($times === null) {
            PHPUnit::assertTrue(
                $matching->isNotEmpty(),
                $this->failure($filter === null ? 'No trace was recorded.' : 'No recorded trace matched the filter.'),
            );
        } else {
            PHPUnit::assertSame(
                $times,
                $matching->count(),
                $this->failure("Expected {$times} matching trace(s), but {$matching->count()} were recorded."),
            );
        }

        return $this;
    }

    public function assertNothingTraced(): self
    {
        $count = $this->observations()->count();

        PHPUnit::assertSame(0, $count, $this->failure("Expected nothing traced, but {$count} observation(s) were recorded."));

        return $this;
    }

    /**
     * @param (Closure(RecordedObservation): bool)|null $filter
     */
    public function assertObservation(string $name, Closure|null $filter = null): self
    {
        $matching = $this->named($name)->filter($filter ?? static fn (): bool => true);

        PHPUnit::assertTrue(
            $matching->isNotEmpty(),
            $this->failure($filter === null
                ? "No observation named [{$name}] was recorded."
                : "No observation named [{$name}] matched the filter."),
        );

        return $this;
    }

    public function assertNoObservation(string $name): self
    {
        PHPUnit::assertTrue(
            $this->named($name)->isEmpty(),
            $this->failure("An observation named [{$name}] was recorded."),
        );

        return $this;
    }

    public function assertObservationCount(int $count, ObservationType|null $type = null): self
    {
        $actual = $this->observations(
            $type === null ? null : static fn (RecordedObservation $observation): bool => $observation->type === $type,
        )->count();
        $what = $type === null ? 'observation(s)' : "{$type->value} observation(s)";

        PHPUnit::assertSame($count, $actual, $this->failure("Expected {$count} {$what}, but {$actual} were recorded."));

        return $this;
    }

    /**
     * The PHI guard: passes when no observation carries input, output or messages.
     */
    public function assertNoContentSent(): self
    {
        $leaking = $this->observations(static fn (RecordedObservation $observation): bool => $observation->hasContent())
            ->map(static fn (RecordedObservation $observation): string => "{$observation->type->value} [{$observation->name}]");

        PHPUnit::assertTrue(
            $leaking->isEmpty(),
            $this->failure('Content was sent to Langfuse by: ' . $leaking->implode(', ') . '.'),
        );

        return $this;
    }

    /**
     * Scores as they were sent, in the order they were created; only those that survived sampling.
     *
     * @param (Closure(RecordedScore): bool)|null $filter
     *
     * @return Collection<int, RecordedScore>
     */
    public function scores(Closure|null $filter = null): Collection
    {
        $this->tracer()->flush();

        $scores = new Collection($this->scores);

        return $filter === null ? $scores : $scores->filter($filter)->values();
    }

    /**
     * @param (Closure(RecordedScore): bool)|null $filter
     */
    public function assertScored(string $name, Closure|null $filter = null, int|null $times = null): self
    {
        $matching = $this->scores(static fn (RecordedScore $score): bool => $score->name === $name)
            ->filter($filter ?? static fn (): bool => true);

        if ($times === null) {
            PHPUnit::assertTrue(
                $matching->isNotEmpty(),
                $this->scoreFailure($filter === null
                    ? "No score named [{$name}] was recorded."
                    : "No score named [{$name}] matched the filter."),
            );
        } else {
            PHPUnit::assertSame(
                $times,
                $matching->count(),
                $this->scoreFailure("Expected {$times} score(s) named [{$name}], but {$matching->count()} were recorded."),
            );
        }

        return $this;
    }

    public function assertNotScored(string $name): self
    {
        $count = $this->scores(static fn (RecordedScore $score): bool => $score->name === $name)->count();

        PHPUnit::assertSame(0, $count, $this->scoreFailure("A score named [{$name}] was recorded."));

        return $this;
    }

    public function assertNothingScored(): self
    {
        $count = $this->scores()->count();

        PHPUnit::assertSame(0, $count, $this->scoreFailure("Expected nothing scored, but {$count} score(s) were recorded."));

        return $this;
    }

    /**
     * The recorded traces as an indented tree, for failure messages and for debugging a test.
     */
    public function dump(): string
    {
        $traces = $this->traces();

        if ($traces->isEmpty()) {
            return 'Nothing was traced.';
        }

        $lines = [];

        foreach ($traces as $trace) {
            $lines[] = "trace {$trace->id} [{$trace->name()}]";
            $this->dumpNode($trace, $trace->root(), 1, $lines);

            $orphans = $trace->observations()->reject(
                static fn (RecordedObservation $observation): bool => in_array($observation->id, self::reachable($trace, $trace->root()), true),
            );

            foreach ($orphans as $orphan) {
                $this->dumpNode($trace, $orphan, 1, $lines);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return Collection<int, RecordedObservation>
     */
    private function named(string $name): Collection
    {
        return $this->observations(static fn (RecordedObservation $observation): bool => $observation->name === $name);
    }

    /**
     * @param list<string> $lines
     */
    private function dumpNode(RecordedTrace $trace, RecordedObservation $observation, int $depth, array &$lines): void
    {
        $details = array_filter([
            $observation->model,
            $observation->level === ObservationLevel::Default
                ? null
                : $observation->level->value . ($observation->statusMessage === null ? '' : ": {$observation->statusMessage}"),
            $observation->hasContent() ? 'content' : null,
        ]);

        $lines[] = str_repeat('  ', $depth)
            . "{$observation->type->value} [{$observation->name}]"
            . ($details === [] ? '' : ' (' . implode(', ', $details) . ')');

        foreach ($trace->childrenOf($observation) as $child) {
            $this->dumpNode($trace, $child, $depth + 1, $lines);
        }
    }

    /**
     * @return list<string>
     */
    private static function reachable(RecordedTrace $trace, RecordedObservation $from): array
    {
        $ids = [$from->id];

        foreach ($trace->childrenOf($from) as $child) {
            $ids = [...$ids, ...self::reachable($trace, $child)];
        }

        return $ids;
    }

    private function failure(string $message): string
    {
        return $message . "\n\nRecorded:\n" . $this->dump();
    }

    private function scoreFailure(string $message): string
    {
        $lines = array_map(
            static fn (RecordedScore $score): string => sprintf(
                '  %s = %s (%s %s)',
                $score->name,
                is_string($score->value) ? $score->value : (string) $score->value,
                $score->subject()['kind'],
                $score->subject()['id'] ?? '',
            ),
            $this->scores,
        );

        return $message . "\n\nScores:\n" . ($lines === [] ? '  none' : implode("\n", $lines));
    }

    private function tracer(): Tracer
    {
        return $this->app->make(Tracer::class);
    }
}
