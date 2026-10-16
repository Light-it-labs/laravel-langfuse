<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tracing;

use Closure;
use Generator;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * @internal Runs a closure with an observation current: Python's `@observe` and
 * `start_as_current_observation`, shared by the facade and by `Observation`.
 */
final class ObservedCall
{
    /**
     * Python's `@observe`: the return value becomes the output when captured, and a throw marks
     * the observation ERROR. A returned generator or stream is consumed after the closure returns,
     * so the observation stays open until it is, and the work it does nests under the observation
     * with the propagated attributes in force at return, as Python's copied context gives.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     *
     * @return (TReturn is Generator ? Generator<mixed, mixed, mixed, mixed> : TReturn)
     */
    public static function observe(Tracer $tracer, Observation $observation, Closure $callback, bool|null $captureOutput): mixed
    {
        try {
            $result = $tracer->withActive($observation, static fn (): mixed => $callback($observation));
        } catch (Throwable $exception) {
            $observation->fail($exception);
            $observation->end();

            throw $exception;
        }

        $capture = $captureOutput ?? $tracer->capturesContent();

        if ($result instanceof Generator) {
            return self::generator($tracer, $observation, $result, $tracer->propagation(), $capture);
        }

        if ($result instanceof StreamableAgentResponse) {
            self::endAfterAgentStream($tracer, $observation, $result, $capture);

            return $result;
        }

        if ($result instanceof StreamedResponse) {
            self::endAfterStreamedResponse($tracer, $observation, $result, $tracer->propagation(), $capture);

            return $result;
        }

        if ($capture) {
            $observation->update(output: $result);
        }

        $observation->end();

        return $result;
    }

    /**
     * Python's `start_as_current_observation`: nothing is captured on its own, and `endOnExit:
     * false` leaves the observation open for the caller to end. A throw is recorded as
     * OpenTelemetry records an exception escaping the block, as the exception's class and message.
     *
     * @template TReturn
     *
     * @param Closure(Observation): TReturn $callback
     *
     * @return TReturn
     */
    public static function asCurrent(Tracer $tracer, Observation $observation, Closure $callback, bool $endOnExit): mixed
    {
        try {
            return $tracer->withActive($observation, static fn (): mixed => $callback($observation));
        } catch (Throwable $exception) {
            $observation->fail((new \ReflectionClass($exception))->getShortName() . ': ' . $exception->getMessage());

            throw $exception;
        } finally {
            if ($endOnExit) {
                $observation->end();
            }
        }
    }

    /**
     * Python's `_ContextPreservedSyncGeneratorWrapper`. Its `finally` runs whether the generator
     * completes, fails or is abandoned, so the observation ends exactly once; an abandoned one keeps
     * what it had produced so far.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     *
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    private static function generator(
        Tracer $tracer,
        Observation $observation,
        Generator $generator,
        PropagatedAttributes $propagation,
        bool $capture,
    ): Generator {
        $items = [];
        $failed = false;

        try {
            $tracer->resume($observation, $propagation, static fn (): mixed => $generator->current());

            while ($generator->valid()) {
                $key = $generator->key();
                $item = $generator->current();

                if ($capture) {
                    $items[] = $item;
                }

                try {
                    $sent = yield $key => $item;
                    $advance = static fn (): mixed => $generator->send($sent);
                } catch (Throwable $thrown) {
                    $advance = static fn (): mixed => $generator->throw($thrown);
                }

                $tracer->resume($observation, $propagation, $advance);
            }

            return $generator->getReturn();
        } catch (Throwable $exception) {
            $failed = true;
            $observation->fail($exception);

            throw $exception;
        } finally {
            if ($capture && ! $failed) {
                $observation->update(output: self::joined($items));
            }

            $observation->end();
        }
    }

    /**
     * A laravel/ai stream ends the observation when it does, and its agent run finds the
     * observation as its parent by invocation id.
     */
    private static function endAfterAgentStream(Tracer $tracer, Observation $observation, StreamableAgentResponse $response, bool $capture): void
    {
        $invocationId = $response->invocationId;

        $tracer->reserveParent($invocationId, $observation);
        $tracer->endWithStream($invocationId, $observation);

        $response->then(static function (StreamedAgentResponse $streamed) use ($tracer, $observation, $invocationId, $capture): void {
            if ($capture) {
                $observation->update(output: $streamed->text);
            }

            $tracer->streamEnded($invocationId);
            $observation->end();
        });
    }

    /**
     * Python wraps a Starlette `StreamingResponse`'s body the same way; Symfony's equivalent is the
     * callback that writes the body when the response is sent. With capture on, what it writes is
     * recorded as it passes through.
     */
    private static function endAfterStreamedResponse(
        Tracer $tracer,
        Observation $observation,
        StreamedResponse $response,
        PropagatedAttributes $propagation,
        bool $capture,
    ): void {
        $callback = $response->getCallback();

        if ($callback === null) {
            $observation->end();

            return;
        }

        $response->setCallback(static function () use ($tracer, $observation, $callback, $propagation, $capture): void {
            $written = '';
            $failed = false;
            $level = 0;

            if ($capture) {
                ob_start(static function (string $buffer) use (&$written): string {
                    $written .= $buffer;

                    return $buffer;
                }, 1);
                $level = ob_get_level();
            }

            try {
                $tracer->resume($observation, $propagation, static fn (): mixed => $callback());
            } catch (Throwable $exception) {
                $failed = true;
                $observation->fail($exception);

                throw $exception;
            } finally {
                if ($capture && ob_get_level() === $level) {
                    ob_end_flush();
                }

                if ($capture && ! $failed) {
                    $observation->update(output: $written);
                }

                $observation->end();
            }
        });
    }

    /**
     * @param list<mixed> $items
     */
    private static function joined(array $items): mixed
    {
        foreach ($items as $item) {
            if (! is_string($item)) {
                return $items;
            }
        }

        return implode('', $items);
    }
}
