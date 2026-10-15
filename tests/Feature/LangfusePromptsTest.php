<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Lightit\Langfuse\LangfusePrompts;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

const FALLBACK = 'The instructions compiled into the build.';

function prompts(): LangfusePrompts
{
    return app(LangfusePrompts::class);
}

function mockPrompt(array $body, int $status = 200): MockClient
{
    return MockClient::global([
        GetPromptRequest::class => MockResponse::make($body, $status),
    ]);
}

beforeEach(function (): void {
    Cache::flush();
    Context::flush();
    Config::set('langfuse.prompts.enabled', true);
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

describe('resolving a managed prompt', function (): void {
    it('serves the Langfuse copy and records the version it used', function (): void {
        mockPrompt(['prompt' => 'Instructions from Langfuse.', 'version' => 7]);

        $resolved = prompts()->resolve('example-instructions', FALLBACK);

        expect($resolved)->toBe('Instructions from Langfuse.')
            ->and(Context::get(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBe('example-instructions')
            ->and(Context::get(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBe(7);
    });

    it('caches the fetch, so a second draft in the same window costs no request', function (): void {
        $mock = mockPrompt(['prompt' => 'Instructions from Langfuse.', 'version' => 7]);

        prompts()->resolve('example-instructions', FALLBACK);
        $second = prompts()->resolve('example-instructions', FALLBACK);

        expect($second)->toBe('Instructions from Langfuse.');
        $mock->assertSentCount(1);
    });
});

describe('falling back to the compiled instructions', function (): void {
    it('never reaches Langfuse while prompt management is disabled', function (): void {
        Config::set('langfuse.prompts.enabled', false);
        $mock = mockPrompt(['prompt' => 'Instructions from Langfuse.', 'version' => 7]);

        expect(prompts()->resolve('example-instructions', FALLBACK))->toBe(FALLBACK);

        $mock->assertSentCount(0);
    });

    it('falls back when Langfuse answers with an error, so the draft still runs', function (): void {
        mockPrompt(['message' => 'not found'], 404);

        expect(prompts()->resolve('example-instructions', FALLBACK))->toBe(FALLBACK);
    });

    it('asks a failing Langfuse once per instance, since the tracer and laravel/ai both resolve', function (): void {
        $mock = mockPrompt(['message' => 'unavailable'], 503);
        $prompts = prompts();

        $prompts->resolve('example-instructions', FALLBACK);
        $second = $prompts->resolve('example-instructions', FALLBACK);

        expect($second)->toBe(FALLBACK)
            ->and(Context::get(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBeNull();
        $mock->assertSentCount(3);
    });

    it('falls back when the payload carries no usable prompt', function (): void {
        mockPrompt(['prompt' => '   ', 'version' => 7]);

        expect(prompts()->resolve('example-instructions', FALLBACK))->toBe(FALLBACK);
    });

    it('publishes no prompt version to Context when it falls back', function (): void {
        mockPrompt(['message' => 'boom'], 500);

        prompts()->resolve('example-instructions', FALLBACK);

        expect(Context::get(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBeNull()
            ->and(Context::get(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBeNull();
    });
});

describe('the shipped default', function (): void {
    it('ships disabled, so enabling it is always a deliberate act', function (): void {
        expect(packageConfig()['prompts']['enabled'])->toBeFalse();
    });
});
