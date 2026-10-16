<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Closure;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolResult;
use Lightit\Langfuse\LangfusePrompts;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\Tracer;
use Lightit\Langfuse\Tracing\UsageDetails;
use Throwable;

/**
 * Traces laravel/ai agent runs with nothing to configure: one `agent` observation per invocation,
 * a `generation` per step of each failover attempt, and a `tool` per tool call beside the
 * generation that asked for it. A run with nothing active opens its own trace; inside an open
 * observation it nests, as an instrumented call does in the Python SDK.
 *
 * Every handler swallows its own failures, because tracing must never break the agent it watches.
 * The listener is scoped with the tracer, so a run left unfinished never leaks into the next
 * request or job.
 */
final class TraceAgentInvocations
{
    /** @var array<string, AgentRun> */
    private array $runs = [];

    /**
     * Every open tool observation, so an agent prompted inside a tool handler can find it.
     *
     * @var array<string, Observation>
     */
    private array $tools = [];

    public function __construct(
        private readonly Tracer $tracer,
    ) {
    }

    /**
     * Each class is listed, subclasses included, because Laravel never routes an event to the
     * listeners of its parent class.
     *
     * @return array<class-string, string>
     */
    public static function subscribe(): array
    {
        return [
            PromptingAgent::class => 'handlePromptingAgent',
            StreamingAgent::class => 'handlePromptingAgent',
            StartingStep::class => 'handleStartingStep',
            StepCompleted::class => 'handleStepCompleted',
            StepFailed::class => 'handleStepFailed',
            InvokingTool::class => 'handleInvokingTool',
            ToolInvoked::class => 'handleToolInvoked',
            ToolFailed::class => 'handleToolFailed',
            AgentFailedOver::class => 'handleAgentFailedOver',
            AgentPrompted::class => 'handleAgentPrompted',
            AgentStreamed::class => 'handleAgentPrompted',
            AgentFailed::class => 'handleAgentFailed',
            ToolApprovalRequested::class => 'handleToolApprovalRequested',
            ToolApprovalResolved::class => 'handleToolApprovalResolved',
        ];
    }

    /**
     * Fires once per failover attempt with the same invocation id: the first opens the run, each
     * one resolves the instructions the attempt is about to send.
     */
    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run === null) {
                if (! $this->tracer->isEnabled()) {
                    return;
                }

                $run = $this->runs[$event->invocationId] = $this->open($event);
            } else {
                $run->settleFailedStep();
            }

            $this->resolveInstructions($run, $event->prompt->agent);
        });
    }

    public function handleStartingStep(StartingStep $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run === null) {
                return;
            }

            $provider = $event->provider->name();

            $run->generations[$event->stepNumber] = $this->tracer->startObservation(
                name: $run->observation->name,
                as: ObservationType::Generation,
                parent: $run->observation,
                input: $this->tracer->capturesContent()
                    ? AgentPayload::messages($run->instructions, $event->messages)
                    : null,
                metadata: [
                    'step' => $event->stepNumber,
                    'provider' => $provider,
                    'invocation_id' => $event->invocationId,
                ],
                model: $event->model,
                modelParameters: AgentPayload::modelParameters($event->options, $provider),
                promptName: $run->promptName,
                promptVersion: $run->promptVersion,
            );
            $this->inheritRunSession($run, $run->generations[$event->stepNumber]);
        });
    }

    public function handleStepCompleted(StepCompleted $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;
            $generation = $run?->generations[$event->stepNumber] ?? null;

            if ($run === null || $generation === null) {
                return;
            }

            unset($run->generations[$event->stepNumber]);

            $response = $event->response;
            $usage = UsageDetails::from($response->usage);

            $generation->update(
                output: $this->tracer->capturesContent() ? AgentPayload::stepOutput($response) : null,
                metadata: ['finish_reason' => $response->finishReason->value],
                model: $response->meta->model ?? $event->model,
                usageDetails: $usage === [] ? null : $usage,
            );

            $run->finish($generation);
        });
    }

    /**
     * The generation stays open a moment longer: if laravel/ai fails over next, `AgentFailedOver`
     * still has to mark it.
     */
    public function handleStepFailed(StepFailed $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;
            $generation = $run?->generations[$event->stepNumber] ?? null;

            if ($run === null || $generation === null) {
                return;
            }

            unset($run->generations[$event->stepNumber]);

            $generation->fail($event->exception);
            $run->settleFailedStep();
            $run->failedStep = [$generation, OtelTimestamp::now()];
            $generation->finishedAt($run->failedStep[1]);
        });
    }

    public function handleAgentFailedOver(AgentFailedOver $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run?->failedStep === null) {
                return;
            }

            $run->failedStep[0]->update(metadata: ['failed_over' => true]);
            $run->settleFailedStep();
        });
    }

    /**
     * A tool is current while its handler runs, so an agent or a wrapper called from inside it nests
     * under the tool.
     */
    public function handleInvokingTool(InvokingTool $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run === null) {
                return;
            }

            $tool = $this->tracer->startObservation(
                name: AgentPayload::toolName($event->tool),
                as: ObservationType::Tool,
                parent: $run->observation,
                input: $this->tracer->capturesContent() ? $event->arguments : null,
            );

            $this->inheritRunSession($run, $tool);
            $run->tools[$event->toolInvocationId] = $tool;
            $this->tools[$event->toolInvocationId] = $tool;
            $this->tracer->activate($tool);
        });
    }

    public function handleToolInvoked(ToolInvoked $event): void
    {
        $this->guard(function () use ($event): void {
            $this->endTool($event->invocationId, $event->toolInvocationId, static function (Observation $tool, bool $capture) use ($event): void {
                $tool->update(output: $capture ? $event->result : null);
            });
        });
    }

    public function handleToolFailed(ToolFailed $event): void
    {
        $this->guard(function () use ($event): void {
            $this->endTool($event->invocationId, $event->toolInvocationId, static function (Observation $tool) use ($event): void {
                $tool->fail($event->exception);
            });
        });
    }

    /**
     * A run that paused for approval ends once `ToolApprovalRequested` has marked it, which laravel/ai
     * dispatches right after this event under the same condition.
     */
    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run === null) {
                return;
            }

            $response = $event->response;

            if ($this->tracer->capturesContent()) {
                $run->observation->update(output: $response->text);
            }

            if ($response->hasPendingApprovals()) {
                return;
            }

            $this->close($event->invocationId, $response->conversationId);
        });
    }

    public function handleAgentFailed(AgentFailed $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            // A wrapper that returned this run's stream ends with it, and laravel/ai's then() only
            // reports success.
            $this->tracer->streamFailed($event->invocationId, $event->exception);

            if ($run === null) {
                return;
            }

            $run->observation->fail($event->exception);
            $this->close($event->invocationId, null);
        });
    }

    /**
     * The run's trace ends here, marked with the tools waiting for a decision; the resumed run is a
     * new trace, grouped with this one by the conversation's session id.
     */
    public function handleToolApprovalRequested(ToolApprovalRequested $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            if ($run === null) {
                return;
            }

            $run->observation->update(metadata: [
                'awaiting_approval' => AgentPayload::pendingToolNames($event->pendingApprovals),
            ]);

            $this->close($event->invocationId, $event->conversationId);
        });
    }

    /**
     * laravel/ai dispatches this after the resumed run's `AgentPrompted`, which has already ended its
     * observation, so this only lands should a run still be open; the approved tools themselves are
     * traced as they run.
     */
    public function handleToolApprovalResolved(ToolApprovalResolved $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;

            $run?->observation->update(metadata: [
                'approval_results' => $event->toolResults
                    ->map(static fn (ToolResult $result): array => [
                        'name' => $result->name,
                        'status' => match (true) {
                            $result->denied => 'denied',
                            $result->failed => 'failed',
                            default => 'approved',
                        },
                    ])
                    ->values()
                    ->all(),
            ]);
        });
    }

    private function open(PromptingAgent $event): AgentRun
    {
        $prompt = $event->prompt;
        $agent = $prompt->agent;
        $capture = $this->tracer->capturesContent();
        $streamed = $event instanceof StreamingAgent;

        $observation = $this->tracer->startObservation(
            name: class_basename($agent),
            as: ObservationType::Agent,
            parent: $this->parentFor($event->invocationId, $prompt),
            input: $capture && $prompt->prompt !== '' ? $prompt->prompt : null,
            metadata: [
                'agent' => $agent::class,
                'invocation_id' => $event->invocationId,
                'tools' => AgentPayload::tools($agent) ?: null,
                'attachments' => AgentPayload::attachments($prompt->attachments) ?: null,
                'resumed_from_approval' => $prompt->hasApprovalDecisions() ? true : null,
            ],
        );

        [$sessionId, $awaitsSessionId] = $this->conversationOf($agent);

        if ($observation->propagated->sessionId !== null) {
            $awaitsSessionId = false;
        } elseif ($sessionId !== null) {
            $observation->propagate(PropagatedAttributes::make(sessionId: $sessionId));
        }

        // A stream is iterated by the caller between chunks, and may be abandoned midway, so it is
        // never made current: its tools still are, which is where nested work starts.
        if (! $streamed) {
            $this->tracer->activate($observation);
        }

        return new AgentRun($observation, activated: ! $streamed, awaitsSessionId: $awaitsSessionId && $observation->recording);
    }

    /**
     * A wrapper that returned this stream reserved itself as the parent; otherwise the run nests
     * under whatever is current, which inside a tool handler is the tool. The tool the prompt names
     * is the fallback should nothing be current.
     */
    private function parentFor(string $invocationId, AgentPrompt $prompt): Observation|null
    {
        return $this->tracer->claimReservedParent($invocationId)
            ?? $this->tracer->current()
            ?? $this->tools[$prompt->parentToolInvocationId ?? ''] ?? null;
    }

    /**
     * A session stamped on the run (a continued conversation) is not a scope in force, so its
     * children only carry it when given it explicitly.
     */
    private function inheritRunSession(AgentRun $run, Observation $child): void
    {
        $sessionId = $run->observation->propagated->sessionId;

        if ($sessionId !== null && $child->propagated->sessionId === null) {
            $child->propagate(PropagatedAttributes::make(sessionId: $sessionId));
        }
    }

    /**
     * W8: laravel/ai's conversation id becomes the session id when nothing was propagated. A
     * continued conversation knows it before the run starts; a new one gets it only from the
     * response, so the run's children wait for it.
     *
     * @return array{0: string|null, 1: bool} The id known now, and whether one may come at the end.
     */
    private function conversationOf(Agent $agent): array
    {
        if (! in_array(RemembersConversations::class, class_uses_recursive($agent), true)
            || ! method_exists($agent, 'currentConversation')) {
            return [null, false];
        }

        $conversationId = $agent->currentConversation();

        return is_string($conversationId) && $conversationId !== '' ? [$conversationId, false] : [null, true];
    }

    /**
     * Resolved here, once per attempt, so the generations can show what was sent; resolving them is
     * also what makes `LangfusePrompts` publish the prompt version to link.
     */
    private function resolveInstructions(AgentRun $run, Agent $agent): void
    {
        Context::forgetHidden(LangfusePrompts::CONTEXT_PROMPT_NAME);
        Context::forgetHidden(LangfusePrompts::CONTEXT_PROMPT_VERSION);

        try {
            $run->instructions = (string) $agent->instructions();
        } catch (Throwable) {
            $run->instructions = null;
        }

        $name = Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_NAME);
        $version = Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_VERSION);

        $run->promptName = is_string($name) ? $name : null;
        $run->promptVersion = is_int($version) ? $version : null;
    }

    /**
     * @param Closure(Observation, bool): void $record
     */
    private function endTool(string $invocationId, string $toolInvocationId, Closure $record): void
    {
        $run = $this->runs[$invocationId] ?? null;
        $tool = $run?->tools[$toolInvocationId] ?? null;

        if ($run === null || $tool === null) {
            return;
        }

        unset($run->tools[$toolInvocationId], $this->tools[$toolInvocationId]);

        $record($tool, $this->tracer->capturesContent());
        $this->tracer->deactivate($tool);
        $run->finish($tool);
    }

    private function close(string $invocationId, string|null $conversationId): void
    {
        $run = $this->runs[$invocationId];
        unset($this->runs[$invocationId]);

        foreach (array_keys($run->tools) as $toolInvocationId) {
            $this->tracer->deactivate($run->tools[$toolInvocationId]);
            unset($this->tools[$toolInvocationId]);
        }

        if ($run->activated) {
            $this->tracer->deactivate($run->observation);
        }

        $run->end($run->awaitsSessionId ? $conversationId : null);
    }

    private function guard(Closure $handler): void
    {
        try {
            $handler();
        } catch (Throwable $exception) {
            Log::warning('Langfuse agent tracing failed.', ['reason' => $exception->getMessage()]);
        }
    }
}
