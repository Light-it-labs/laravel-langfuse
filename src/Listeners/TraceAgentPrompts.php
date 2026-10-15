<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Listeners;

use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Lightit\Langfuse\LangfuseTracer;

/**
 * Maps laravel/ai's prompt lifecycle onto Langfuse generation spans. Listening to the events
 * rather than adding agent middleware is deliberate: the middleware pipeline runs once per
 * provider attempt and never sees the exception, which is exactly the half worth tracing.
 */
final readonly class TraceAgentPrompts
{
    public function __construct(
        private LangfuseTracer $tracer,
    ) {
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(): array
    {
        return [
            PromptingAgent::class => 'handlePromptingAgent',
            AgentPrompted::class => 'handleAgentPrompted',
            AgentFailed::class => 'handleAgentFailed',
            StepCompleted::class => 'handleStepCompleted',
            StepFailed::class => 'handleStepFailed',
            AgentFailedOver::class => 'handleAgentFailedOver',
        ];
    }

    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->tracer->openGeneration(
            invocationId: $event->invocationId,
            agent: $event->prompt->agent,
            prompt: $event->prompt->prompt,
            model: $event->prompt->model,
            provider: $event->prompt->provider->name(),
        );
    }

    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $response = $event->response;

        $this->tracer->closeGeneration(
            invocationId: $event->invocationId,
            output: $response->text,
            model: $response->meta->model,
            usage: $response->usage,
        );
    }

    public function handleAgentFailed(AgentFailed $event): void
    {
        $this->tracer->failGeneration($event->invocationId, $event->exception->getMessage());
    }

    public function handleStepCompleted(StepCompleted $event): void
    {
        $this->tracer->recordProviderTime($event->invocationId, $event->time);
    }

    public function handleStepFailed(StepFailed $event): void
    {
        $this->tracer->recordProviderTime($event->invocationId, $event->time);
    }

    public function handleAgentFailedOver(AgentFailedOver $event): void
    {
        $this->tracer->recordFailover($event->invocationId);
    }
}
