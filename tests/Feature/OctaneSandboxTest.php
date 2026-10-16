<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\TextResponse;
use Lightit\Langfuse\Export\Exporter;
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
    SummarizerAgent::fake([new TextResponse('One line.', new Usage(96, 22), new Meta('openai', 'gpt-5-mini'))]);

    Langfuse::observe('request', fn () => (new SummarizerAgent())->prompt('notes'));
    Langfuse::flush();

    $spans = collect($exporter->spans())->keyBy('name');

    expect($spans->keys()->sort()->values()->all())->toBe(['SummarizerAgent', 'request'])
        ->and($exporter->spans())->toHaveCount(3)
        ->and($spans['SummarizerAgent']['parentSpanId'] ?? null)->not->toBeNull();
});
