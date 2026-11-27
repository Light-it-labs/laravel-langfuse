<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Closure;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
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
use Lightit\Langfuse\Support\ExceptionContext;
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
 * A generation records the request laravel/ai sends for its step, read from the HTTP client's
 * events: the one request sent while a step is starting is that step's, because nothing else runs
 * between `StartingStep` and the provider call.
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

    /** The step whose request is about to be sent. */
    private GenerationStep|null $awaitingRequest = null;

    /** The streamed step whose first byte is still to arrive. */
    private GenerationStep|null $awaitingResponse = null;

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
            RequestSending::class => 'handleRequestSending',
            ResponseReceived::class => 'handleResponseReceived',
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

            $driver = $event->provider->driver();
            $api = WireApi::of($driver);
            $parameters = GenerationPayload::modelParameters($api, GenerationPayload::bodyFromOptions($api, $event->options, $event->provider));

            $generation = $this->tracer->startObservation(
                name: GenerationPayload::name($driver),
                as: ObservationType::Generation,
                parent: $run->observation,
                input: $this->tracer->capturesContent()
                    ? AgentPayload::messages($run->instructions, $event->messages)
                    : null,
                model: $event->model,
                modelParameters: $parameters,
                promptName: $run->promptName,
                promptVersion: $run->promptVersion,
            );
            $this->inheritRunSession($run, $generation);

            $run->generations[$event->stepNumber] = $this->awaitingRequest = new GenerationStep(
                $generation,
                $api,
                $event->model,
                $run->streamed,
                $parameters,
            );
        });
    }

    /**
     * Records what was sent, in place of the messages the step started with: the exact body, or
     * Python's view of it for the OpenAI APIs, tools included.
     */
    public function handleRequestSending(RequestSending $event): void
    {
        $this->guard(function () use ($event): void {
            $step = $this->awaitingRequest;
            $body = $step === null ? null : GenerationPayload::requestBody($event->request, $step->model);

            if ($step === null || $body === null) {
                return;
            }

            $this->awaitingRequest = null;
            $step->request = $event->request;
            $step->modelParameters = GenerationPayload::modelParameters($step->api, $body);

            $step->observation->update(
                input: $this->tracer->capturesContent() ? GenerationPayload::input($step->api, $body) : null,
                metadata: GenerationPayload::requestMetadata($step->api, $body),
                modelParameters: $step->modelParameters,
            );

            if ($step->streamed) {
                $this->awaitingResponse = $step;
            }
        });
    }

    /**
     * A streamed response arrives with its headers, just ahead of its first event: Python's
     * completion start time is the first chunk's.
     */
    public function handleResponseReceived(ResponseReceived $event): void
    {
        $this->guard(function () use ($event): void {
            $step = $this->awaitingResponse;

            if ($step === null || $step->request !== $event->request) {
                return;
            }

            $this->awaitingResponse = null;
            $step->observation->update(completionStartTime: OtelTimestamp::now());
        });
    }

    public function handleStepCompleted(StepCompleted $event): void
    {
        $this->guard(function () use ($event): void {
            $run = $this->runs[$event->invocationId] ?? null;
            $step = $run === null ? null : $this->settle($run, $event->stepNumber);

            if ($run === null || $step === null) {
                return;
            }

            $response = $event->response;

            $step->observation->update(
                output: $this->tracer->capturesContent() ? GenerationPayload::output($step->api, $response) : null,
                metadata: GenerationPayload::responseMetadata($step->api, $response, $step->streamed),
                model: $response->meta->model ?? $event->model,
                modelParameters: GenerationPayload::withServiceTier($step->api, $step->modelParameters, $response),
                usageDetails: UsageDetails::from($response->usage),
                costDetails: GenerationPayload::reportedCost($step->api, $response),
            );

            $run->finish($step->observation);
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
            $step = $run === null ? null : $this->settle($run, $event->stepNumber);

            if ($run === null || $step === null) {
                return;
            }

            $generation = $step->observation;
            $generation->update(costDetails: GenerationPayload::failureCost($step->api));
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

        $parent = $this->parentFor($event->invocationId, $prompt);
        $parentRun = $this->runHolding($parent);

        $observation = $this->tracer->startObservation(
            name: class_basename($agent),
            as: ObservationType::Agent,
            parent: $parent,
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
        } elseif ($parentRun !== null) {
            $this->inheritRunSession($parentRun, $observation);
        }

        // Without a session of its own, a run nested in one that learns its id only at the end
        // waits for that id too.
        $awaitsParent = $observation->propagated->sessionId === null && $parentRun?->awaitsSessionId === true;

        // A stream is iterated by the caller between chunks, and may be abandoned midway, so it is
        // never made current: its tools still are, which is where nested work starts.
        if (! $streamed) {
            $this->tracer->activate($observation);
        }

        return new AgentRun(
            $observation,
            streamed: $streamed,
            awaitsSessionId: ($awaitsSessionId || $awaitsParent) && $observation->recording,
            awaitsConversation: $awaitsSessionId && $observation->recording,
            parent: $awaitsParent ? $parentRun : null,
        );
    }

    /**
     * The open run an observation belongs to: the run itself, or one of its open tools.
     */
    private function runHolding(Observation|null $observation): AgentRun|null
    {
        if ($observation === null) {
            return null;
        }

        foreach ($this->runs as $run) {
            if ($run->observation === $observation || in_array($observation, $run->tools, true)) {
                return $run;
            }
        }

        return null;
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
     * Takes an ended step's generation off the run, and stops waiting for its request.
     */
    private function settle(AgentRun $run, int $stepNumber): GenerationStep|null
    {
        $step = $run->generations[$stepNumber] ?? null;
        unset($run->generations[$stepNumber]);

        if ($this->awaitingRequest === $step) {
            $this->awaitingRequest = null;
        }

        if ($this->awaitingResponse === $step) {
            $this->awaitingResponse = null;
        }

        return $step;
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

        if (! $run->streamed) {
            $this->tracer->deactivate($run->observation);
        }

        $run->end($run->awaitsConversation ? $conversationId : null);
    }

    private function guard(Closure $handler): void
    {
        try {
            $handler();
        } catch (Throwable $exception) {
            Log::warning('Langfuse agent tracing failed.', ExceptionContext::of($exception));
        }
    }
}
