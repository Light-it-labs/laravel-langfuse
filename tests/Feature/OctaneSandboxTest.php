<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\WorkLifecycle;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Tests\Support\Agents\SummarizerAgent;
use Lightit\Langfuse\Tests\Support\InMemoryExporter;

/**
 * Octane serves each request from a clone of the application, while the event dispatcher keeps the
 * container it was built with.
 */
function serveFromSandbox(): Container
{
    $sandbox = clone app();
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    $sandbox->forgetScopedInstances();
    Container::setInstance($sandbox);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($sandbox);

    return $sandbox;
}

beforeEach(function (): void {
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
    $this->base = app();
});

afterEach(function (): void {
    Container::setInstance($this->base);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($this->base);
});

it('traces an agent with the request\'s own tracer when served from a cloned application', function (): void {
    $sandbox = serveFromSandbox();
    $exporter = new InMemoryExporter();
    $sandbox->instance(Exporter::class, $exporter);
    SummarizerAgent::fake([new TextResponse('One line.', new TextUsage(96, 22), new Meta('openai', 'gpt-5-mini'))]);

    Langfuse::observe('request', fn () => (new SummarizerAgent())->prompt('notes'));
    Langfuse::flush();

    $spans = collect($exporter->spans())->keyBy('name');

    expect($spans->keys()->sort()->values()->all())->toBe(['OpenAI-generation', 'SummarizerAgent', 'request'])
        ->and($exporter->spans())->toHaveCount(3)
        ->and($spans['SummarizerAgent']['parentSpanId'] ?? null)->not->toBeNull();
});

it('keeps the wrapper on the request\'s tracer when a mask was registered at boot', function (): void {
    // A service provider calling Langfuse::mask() builds the manager in the original application,
    // which every request's clone then shares.
    Langfuse::mask(static fn (mixed $data): mixed => $data);

    $sandbox = serveFromSandbox();
    $exporter = new InMemoryExporter();
    $sandbox->instance(Exporter::class, $exporter);
    SummarizerAgent::fake([new TextResponse('One line.', new TextUsage(96, 22), new Meta('openai', 'gpt-5-mini'))]);

    Langfuse::propagateAttributes(
        fn () => Langfuse::observe('request', fn () => (new SummarizerAgent())->prompt('notes')),
        userId: 'user-1',
    );
    Langfuse::flush();

    $spans = collect($exporter->spans())->keyBy('name');

    expect($exporter->spans())->toHaveCount(3)
        ->and($spans['SummarizerAgent']['parentSpanId'])->toBe($spans['request']['spanId'])
        ->and($spans['SummarizerAgent']['attributes']['user.id'])->toBe('user-1');
});

it('exports what an Octane task or tick traced when it terminates', function (string $event): void {
    if (! class_exists($event)) {
        // The shape Octane dispatches: the application and the clone the unit ran in.
        $namespace = substr($event, 0, (int) strrpos($event, '\\'));
        $class = substr($event, (int) strrpos($event, '\\') + 1);
        eval("namespace {$namespace}; final class {$class} { public function __construct(public \\Illuminate\\Foundation\\Application \$app, public \\Illuminate\\Foundation\\Application \$sandbox) {} }");
    }

    $base = app();
    $sandbox = serveFromSandbox();
    $exporter = new InMemoryExporter();
    $sandbox->instance(Exporter::class, $exporter);

    Langfuse::observe('task', fn () => 'done');
    event(new $event($base, $sandbox));

    expect($exporter->spans())->toHaveCount(1);
})->with([
    'Laravel\\Octane\\Events\\TaskTerminated',
    'Laravel\\Octane\\Events\\TickTerminated',
]);
