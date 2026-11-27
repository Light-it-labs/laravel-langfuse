<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\PropagatedAttributes;

/**
 * @internal What the agent listener remembers about one laravel/ai invocation, from its first
 * `PromptingAgent` to its `AgentPrompted` or `AgentFailed`. Every failover attempt shares it.
 */
final class AgentRun
{
    public string|null $instructions = null;

    public string|null $promptName = null;

    public int|null $promptVersion = null;

    /** @var array<int, GenerationStep> Open generations of the current attempt, by step number. */
    public array $generations = [];

    /** @var array<string, Observation> Open tools, by tool invocation id. */
    public array $tools = [];

    /**
     * The failed generation of an attempt, held open until `AgentFailedOver` can still mark it.
     *
     * @var array{0: Observation, 1: OtelTimestamp}|null
     */
    public array|null $failedStep = null;

    /**
     * Children that already finished, held open so a session id known only at the end of the run
     * can still be stamped on them (W8).
     *
     * @var list<array{0: Observation, 1: OtelTimestamp}>
     */
    private array $finished = [];

    /**
     * @param AgentRun|null $sessionOwner the enclosing run that learns the session id when it ends
     */
    public function __construct(
        public readonly Observation $observation,
        public readonly bool $streamed,
        public readonly bool $awaitsSessionId,
        private readonly AgentRun|null $sessionOwner = null,
    ) {
    }

    /**
     * The run that will stamp this one's session id: itself when it awaits one, else the enclosing
     * run that does.
     */
    public function sessionOwner(): self|null
    {
        return $this->awaitsSessionId ? $this : $this->sessionOwner;
    }

    /**
     * Ends a child now, or once the run that learns the session id ends.
     */
    public function finish(Observation $child, OtelTimestamp|null $at = null): void
    {
        $at ??= OtelTimestamp::now();
        $owner = $this->sessionOwner();

        if ($owner === $this) {
            $this->finished[] = [$child, $at];
            $child->finishedAt($at);

            return;
        }

        if ($owner !== null) {
            $owner->finish($child, $at);

            return;
        }

        $child->end($at);
    }

    public function settleFailedStep(): void
    {
        if ($this->failedStep !== null) {
            [$generation, $at] = $this->failedStep;
            $this->failedStep = null;
            $this->finish($generation, $at);
        }
    }

    /**
     * Ends everything still open under the run, then the run itself, stamping a session id that
     * only became known now.
     */
    public function end(string|null $sessionId): void
    {
        $this->settleFailedStep();

        foreach ($this->generations as $step) {
            $this->finish($step->observation);
        }

        foreach ($this->tools as $child) {
            $this->finish($child);
        }

        $this->generations = [];
        $this->tools = [];

        $session = $sessionId === null ? null : PropagatedAttributes::make(sessionId: $sessionId);

        foreach ($this->finished as [$child, $at]) {
            if ($session !== null) {
                $child->propagate($session);
            }

            $child->end($at);
        }

        $this->finished = [];

        if ($session !== null) {
            $this->observation->propagate($session);
        }

        if ($this->sessionOwner !== null && ! $this->awaitsSessionId) {
            $this->sessionOwner->finish($this->observation);

            return;
        }

        $this->observation->end();
    }
}
