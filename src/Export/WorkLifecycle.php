<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Export;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Support\ExceptionContext;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\Tracer;
use Throwable;

/**
 * Drains the tracer when a unit of work ends, standing in for the Python SDK's background export
 * thread and its `atexit` flush.
 */
final class WorkLifecycle
{
    public const string UNENDED_MESSAGE = 'Not ended before the request finished';

    /**
     * Octane serves requests, `Octane::concurrently` tasks and ticks each from a clone of the
     * application, ending each with its own event; the event carries that clone as `sandbox`.
     */
    private const array OCTANE_UNITS_TERMINATED = [
        'Laravel\Octane\Events\RequestTerminated',
        'Laravel\Octane\Events\TaskTerminated',
        'Laravel\Octane\Events\TickTerminated',
    ];

    public static function register(Application $app, Dispatcher $events): void
    {
        // Runs after the response is sent under FPM and Octane, after `defer()` callbacks, and at
        // the end of an Artisan command.
        $app->terminating(static function (Application $app): void {
            self::finish($app);
        });

        // A client that disconnects mid-response makes PHP abort the script, and Laravel's terminating
        // callbacks never run; shutdown functions still do. Finishing twice is a no-op.
        register_shutdown_function(static function () use ($app): void {
            self::finish($app);
        });

        // A `sync` job runs inside the request or command that dispatched it, whose work is still
        // open; that unit's own end drains it. A failed attempt that will be retried only raises
        // JobExceptionOccurred, and the worker resets the scoped tracer before the retry.
        $events->listen(
            [JobProcessed::class, JobExceptionOccurred::class, JobFailed::class],
            static function (JobProcessed|JobExceptionOccurred|JobFailed $event) use ($app): void {
                if ($event->connectionName !== 'sync') {
                    self::finish($app);
                }
            },
        );

        // Listening by name costs nothing when Octane isn't installed: the events never fire.
        $events->listen(self::OCTANE_UNITS_TERMINATED, static function (object $event) use ($app): void {
            $sandbox = property_exists($event, 'sandbox') ? $event->sandbox : null;

            self::finish($sandbox instanceof Container ? $sandbox : $app);
        });
    }

    /**
     * Ends every observation still open (an abandoned stream, a crash between events) and exports
     * the buffer. The Python SDK drops unended spans; a PHP process won't live to end them later.
     */
    public static function finish(Container $container): void
    {
        if (! $container->resolved(Tracer::class)) {
            return;
        }

        try {
            $tracer = $container->make(Tracer::class);

            foreach ($tracer->openObservations() as $observation) {
                // Finished work held open only to be written to later ends as it finished.
                if ($observation->finishedAt !== null) {
                    $observation->end($observation->finishedAt);

                    continue;
                }

                // An error recorded before the work ended says more than this warning would.
                if ($observation->level !== ObservationLevel::Error) {
                    $observation->update(level: ObservationLevel::Warning, statusMessage: self::UNENDED_MESSAGE);
                }

                $observation->end();
            }

            $tracer->flush();
        } catch (Throwable $exception) {
            Log::warning('Langfuse tracing failed.', ExceptionContext::of($exception));
        }
    }
}
