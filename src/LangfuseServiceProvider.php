<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Log\Context\Events\ContextHydrated;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\QueueExporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Listeners\TraceAgentInvocations;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\QueuedTraceContext;
use Lightit\Langfuse\Tracing\Tracer;

final class LangfuseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/langfuse.php', 'langfuse');

        // A singleton, so a mask registered at boot outlives the per-request tracer.
        $this->app->singleton(Masker::class, static function (Application $app): Masker {
            $masker = new Masker();
            $mask = Config::get('langfuse.mask');

            if (is_string($mask) && $mask !== '') {
                $masker->using(static function (mixed $data) use ($app, $mask): mixed {
                    $instance = $app->make($mask);

                    if (! is_callable($instance)) {
                        throw new InvalidArgumentException("The Langfuse mask [{$mask}] is not invokable.");
                    }

                    return $instance($data);
                });
            }

            return $masker;
        });

        $this->registerExport();

        // The tracer holds one request's observations; a queue worker's or Octane's long-lived
        // container would otherwise leak them into the next unit of work.
        $this->app->scoped(Tracer::class);

        $this->app->singleton(Langfuse::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/langfuse.php' => config_path('langfuse.php'),
        ], 'langfuse-config');

        $this->traceAgentInvocations();
        $this->carryTracesIntoQueuedJobs();
        $this->bootExport();
    }

    /**
     * Scoped like the tracer, because the listener holds the runs still in flight. Listening by
     * class name rather than subscribing an instance resolves it per event, so nothing about
     * tracing is built until an agent runs.
     */
    private function traceAgentInvocations(): void
    {
        $this->app->scoped(TraceAgentInvocations::class);

        foreach (TraceAgentInvocations::subscribe() as $event => $method) {
            Event::listen($event, [TraceAgentInvocations::class, $method]);
        }
    }

    private function carryTracesIntoQueuedJobs(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $events->listen(ContextDehydrating::class, [QueuedTraceContext::class, 'dehydrating']);
        $events->listen(ContextHydrated::class, [QueuedTraceContext::class, 'hydrated']);
    }

    /**
     * `LANGFUSE_EXPORT=deferred` (the default) sends over HTTP from this process at the end of each
     * unit of work; `queue` hands batches to `ExportTracesJob`.
     */
    private function registerExport(): void
    {
        $this->app->bind(Exporter::class, static fn (Application $app): Exporter => Config::get('langfuse.export') === 'queue'
            ? $app->make(QueueExporter::class)
            : $app->make(HttpExporter::class));
    }

    private function bootExport(): void
    {
        WorkLifecycle::register($this->app, $this->app->make(Dispatcher::class));
    }
}
