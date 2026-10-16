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

    public function __construct(
        public readonly Observation $observation,
        public readonly bool $streamed,
        public readonly bool $awaitsSessionId,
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

        $this->observation->end();
    }
}
