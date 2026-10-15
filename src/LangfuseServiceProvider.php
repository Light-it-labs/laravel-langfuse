<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Lightit\Langfuse\Listeners\TraceAgentPrompts;

final class LangfuseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/langfuse.php', 'langfuse');

        // The tracer collects spans per request; a queue worker's long-lived container would
        // otherwise leak them into the next job.
        $this->app->scoped(LangfuseTracer::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/langfuse.php' => config_path('langfuse.php'),
        ], 'langfuse-config');

        Event::subscribe(TraceAgentPrompts::class);
    }
}
