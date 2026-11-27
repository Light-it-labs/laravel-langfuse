<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Illuminate\Contracts\Container\Container;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Log\Context\Events\ContextHydrated;
use Illuminate\Log\Context\Repository;
use Lightit\Langfuse\Support\ExceptionContext;
use Throwable;

/**
 * Carries the open trace into queued jobs through Laravel's hidden `Context`, which is what crosses
 * into the worker: a job dispatched inside an observation nests under it in the dispatching trace,
 * with its sampling verdict and propagated attributes, and a job dispatched with nothing open starts
 * its own trace. There is no opt-out; dispatching outside any observation gives a separate trace.
 */
final readonly class QueuedTraceContext
{
    public const TRACE = 'langfuse.trace';

    public const PROPAGATION = 'langfuse.propagation';

    public function __construct(private Container $app)
    {
    }

    public function dehydrating(ContextDehydrating $event): void
    {
        $this->guarded(function () use ($event): void {
            $this->write($event->context);
        });
    }

    public function hydrated(ContextHydrated $event): void
    {
        $this->guarded(function () use ($event): void {
            $this->read($event->context);
        });
    }

    private function write(Repository $context): void
    {
        // The copy being serialized may carry values hydrated earlier in this process; they must
        // never outlive the trace they describe.
        $context->forgetHidden(self::TRACE);
        $context->forgetHidden(self::PROPAGATION);

        if (! $this->app->resolved(Tracer::class)) {
            return;
        }

        $tracer = $this->app->make(Tracer::class);
        $parent = $tracer->traceContext();
        $propagation = $tracer->propagation();

        if ($parent !== null) {
            $context->addHidden(self::TRACE, $parent->toArray());
        }

        if ($tracer->isEnabled() && ! $propagation->isEmpty()) {
            $context->addHidden(self::PROPAGATION, $propagation->toArray());
        }
    }

    private function read(Repository $context): void
    {
        $trace = $context->getHidden(self::TRACE);
        $propagation = $context->getHidden(self::PROPAGATION);

        if ($trace === null && $propagation === null && ! $this->app->resolved(Tracer::class)) {
            return;
        }

        $tracer = $this->app->make(Tracer::class);

        // The sync queue hydrates in the dispatching process, where the job already runs inside the
        // live observation.
        if ($tracer->current() !== null) {
            return;
        }

        $tracer->continueTrace(RemoteParent::fromArray($trace), $this->propagation($propagation));
    }

    private function propagation(mixed $values): PropagatedAttributes
    {
        if (! is_array($values)) {
            return PropagatedAttributes::none();
        }

        $keyed = [];

        foreach ($values as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return PropagatedAttributes::fromArray($keyed);
    }

    /**
     * @param \Closure(): void $callback
     */
    private function guarded(\Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            $this->app->make('log')->warning('Langfuse tracing failed.', ExceptionContext::of($exception));
        }
    }
}
