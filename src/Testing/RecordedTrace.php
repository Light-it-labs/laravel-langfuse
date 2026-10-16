<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Testing;

use Illuminate\Support\Collection;

/**
 * The observations of one trace. Langfuse derives a trace from its observations, so the name here
 * is derived the same way: the latest explicit trace name, else the root's name.
 */
final readonly class RecordedTrace
{
    /**
     * @param Collection<int, RecordedObservation> $observations in start order
     */
    public function __construct(
        public string $id,
        private Collection $observations,
    ) {
    }

    public function name(): string
    {
        $named = $this->observations->filter(static fn (RecordedObservation $observation): bool => $observation->traceName !== null);

        return $named->last()->traceName ?? $this->root()->name;
    }

    /**
     * The observation without a parent; for a trace joined from another process, the first one
     * whose parent wasn't recorded here.
     */
    public function root(): RecordedObservation
    {
        $ids = $this->observations->pluck('id')->all();

        $root = $this->observations->first(
            static fn (RecordedObservation $observation): bool => $observation->parentId === null || ! in_array($observation->parentId, $ids, true),
        );

        return $root ?? $this->observations->firstOrFail();
    }

    /**
     * @return Collection<int, RecordedObservation>
     */
    public function observations(): Collection
    {
        return $this->observations;
    }

    /**
     * @return Collection<int, RecordedObservation>
     */
    public function childrenOf(RecordedObservation $parent): Collection
    {
        return $this->observations
            ->filter(static fn (RecordedObservation $observation): bool => $observation->parentId === $parent->id)
            ->values();
    }
}
