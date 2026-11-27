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
     * @param bool $awaitsSessionId whether finished children wait for a session id the run ends with,
     *                              its own conversation's or the parent run's
     * @param bool $awaitsConversation whether the id comes from this run's own new conversation
     * @param AgentRun|null $parent the run this one is nested under, which ends what this one holds
     *                              when the id is the parent's to learn
     */
    public function __construct(
        public readonly Observation $observation,
        public readonly bool $streamed,
        public readonly bool $awaitsSessionId,
        public readonly bool $awaitsConversation = false,
        public readonly AgentRun|null $parent = null,
    ) {
    }

    /**
     * Ends a child now, or once the run ends when the session id is still to come.
     */
    public function finish(Observation $child, OtelTimestamp|null $at = null): void
    {
        $at ??= OtelTimestamp::now();

        if ($this->awaitsSessionId) {
            $this->finished[] = [$child, $at];
            $child->finishedAt($at);

            return;
        }

        $child->end($at);
    }

    /**
     * Holds an observation a nested run already finished, to end with this run.
     */
    public function hold(Observation $observation, OtelTimestamp $at): void
    {
        $this->finished[] = [$observation, $at];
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

        // A run nested in one still waiting for its new conversation (laravel/ai titles a new
        // conversation with an agent run of its own) hands everything to it, to end with its id.
        if ($sessionId === null && $this->parent?->awaitsSessionId === true) {
            foreach ($this->finished as [$child, $at]) {
                $this->parent->hold($child, $at);
            }

            $this->finished = [];
            $at = OtelTimestamp::now();
            $this->observation->finishedAt($at);
            $this->parent->hold($this->observation, $at);

            return;
        }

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

        $this->observation->end();
    }
}
