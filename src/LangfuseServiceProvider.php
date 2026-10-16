<?php

declare(strict_types=1);

namespace Lightit\Langfuse;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Export\QueueExporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Tracing\Masker;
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
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/langfuse.php' => config_path('langfuse.php'),
        ], 'langfuse-config');

        $this->bootExport();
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
