<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Lightit\Langfuse\Export\Exporter;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\Prompts\ChatPrompt;
use Lightit\Langfuse\Prompts\PromptNotFound;
use Lightit\Langfuse\Prompts\TextPrompt;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Testing\RecordedObservation;
use Lightit\Langfuse\Tests\E2e\Support\LangfuseApi;
use Lightit\Langfuse\Tests\E2e\Support\TeeExporter;
use Lightit\Langfuse\Tests\Support\Agents\LivePromptAgent;

/**
 * Prompt management against the local Langfuse: synthetic prompts are created, fetched, compiled
 * and linked to generations that are then read back.
 */
beforeEach(function (): void {
    if (getenv('LANGFUSE_E2E') !== '1') {
        $this->markTestSkipped('Set LANGFUSE_E2E=1 with docker/langfuse running.');
    }

    $this->api = LangfuseApi::fromEnv();

    if (! $this->api->isReachable()) {
        $this->fail("Langfuse is not reachable at {$this->api->host()}; start docker/langfuse first.");
    }

    Cache::flush();
    Config::set('langfuse.host', $this->api->host());
    Config::set('langfuse.public_key', $this->api->publicKey());
    Config::set('langfuse.secret_key', $this->api->secretKey());
    Config::set('langfuse.environment', 'e2e');
    Config::set('langfuse.capture_content', true);
    Config::set('langfuse.prompts.enabled', true);

    $this->fake = LangfuseFake::install();
    app()->instance(Exporter::class, new TeeExporter($this->fake, app(HttpExporter::class)));
    // A new unit of work: the tracer and the scoped listener that holds it start fresh together.
    app()->forgetScopedInstances();

    $this->name = 'e2e/prompts-' . Str::lower(Str::random(8));

    /**
     * @return array<string, array<string, mixed>> the read-back observations by name
     */
    $this->readBack = function (): array {
        Langfuse::flush();
        $recorded = $this->fake->observations();
        $traceId = $recorded->first(fn (RecordedObservation $o): bool => true)?->traceId;

        return collect($this->api->observations((string) $traceId, $recorded->count()))->keyBy('name')->all();
    };
});

it('fetches and compiles a text prompt, and links the agent generation it instructed', function (): void {
    $created = Langfuse::createPrompt($this->name, 'You support {{product}} for [PATIENT].', labels: ['production'], tags: ['e2e'], config: ['temperature' => 0.1], commitMessage: 'synthetic');
    LivePromptAgent::$promptName = $this->name;

    $prompt = Langfuse::getPrompt($this->name);

    expect($prompt)->toBeInstanceOf(TextPrompt::class)
        ->and($prompt->version)->toBe($created->version)
        ->and($prompt->labels)->toContain('production')
        ->and($prompt->tags)->toBe(['e2e'])
        ->and($prompt->config)->toBe(['temperature' => 0.1])
        ->and($prompt->commitMessage)->toBe('synthetic')
        ->and($prompt->isFallback)->toBeFalse()
        ->and($prompt->compile(product: 'Acme'))->toBe('You support Acme for [PATIENT].');

    LivePromptAgent::fake(['ok']);
    (new LivePromptAgent())->prompt('Hi');

    $generation = collect(($this->readBack)())->first(fn (array $row): bool => $row['type'] === 'GENERATION');

    expect($generation['promptName'])->toBe($this->name)
        ->and($generation['promptVersion'])->toBe($created->version)
        ->and($generation['promptId'])->not->toBe('');
});

it('fetches and compiles a chat prompt with a placeholder, and links a generation to it', function (): void {
    $created = Langfuse::createPrompt($this->name, [
        ['role' => 'system', 'content' => 'You support {{product}}.'],
        ['type' => 'placeholder', 'name' => 'history'],
    ], labels: ['production'], type: 'chat');

    $prompt = Langfuse::getPrompt($this->name, type: 'chat');

    expect($prompt)->toBeInstanceOf(ChatPrompt::class)
        ->and($prompt->version)->toBe($created->version)
        ->and($prompt->compile(product: 'Acme', history: [['role' => 'user', 'content' => 'Hi']]))->toBe([
            ['role' => 'system', 'content' => 'You support Acme.'],
            ['role' => 'user', 'content' => 'Hi'],
        ]);

    Langfuse::startObservation('chat-call', as: 'generation', prompt: $prompt)->end();

    $generation = ($this->readBack)()['chat-call'];

    expect($generation['promptName'])->toBe($this->name)
        ->and($generation['promptVersion'])->toBe($created->version);
});

it('moves a label with updatePrompt and serves that version by label', function (): void {
    $first = Langfuse::createPrompt($this->name, 'First.', labels: ['production']);
    Langfuse::createPrompt($this->name, 'Second.', labels: ['production']);

    Langfuse::updatePrompt($this->name, $first->version, ['staging']);

    expect(Langfuse::getPrompt($this->name, label: 'staging')->prompt)->toBe('First.')
        ->and(Langfuse::getPrompt($this->name)->prompt)->toBe('Second.')
        ->and(Langfuse::getPrompt($this->name, version: $first->version)->prompt)->toBe('First.');
});

it('throws PromptNotFound for an unknown prompt and serves a fallback for it', function (): void {
    expect(fn () => Langfuse::getPrompt($this->name, maxRetries: 0))->toThrow(PromptNotFound::class)
        ->and(Langfuse::getPrompt($this->name, fallback: 'Compiled in.', maxRetries: 0)->isFallback)->toBeTrue();
});
