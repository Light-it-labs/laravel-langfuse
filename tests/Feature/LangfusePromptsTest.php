<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Lightit\Langfuse\Facades\Langfuse;
use Lightit\Langfuse\LangfusePrompts;
use Lightit\Langfuse\Prompts\ChatPrompt;
use Lightit\Langfuse\Prompts\LinkablePrompt;
use Lightit\Langfuse\Prompts\PromptNotFound;
use Lightit\Langfuse\Prompts\PromptRequestFailed;
use Lightit\Langfuse\Prompts\SdkNotInitialized;
use Lightit\Langfuse\Prompts\TextPrompt;
use Lightit\Langfuse\Requests\CreatePromptRequest;
use Lightit\Langfuse\Requests\GetPromptRequest;
use Lightit\Langfuse\Requests\UpdatePromptVersionRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Response;

const FALLBACK = 'The instructions compiled into the build.';

function prompts(): LangfusePrompts
{
    return app(LangfusePrompts::class);
}

/**
 * A synthetic prompt as the Langfuse API returns it.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function promptPayload(array $overrides = []): array
{
    return [
        'id' => 'prompt-1',
        'name' => 'support/system',
        'version' => 7,
        'type' => 'text',
        'prompt' => 'You are a {{tone}} assistant.',
        'config' => ['temperature' => 0.2],
        'labels' => ['production', 'latest'],
        'tags' => ['support'],
        'commitMessage' => 'Tone as a variable',
        ...$overrides,
    ];
}

function chatPayload(): array
{
    return promptPayload([
        'name' => 'support/chat',
        'type' => 'chat',
        'prompt' => [
            ['type' => 'chatmessage', 'role' => 'system', 'content' => 'You are a {{tone}} assistant.'],
            ['type' => 'placeholder', 'name' => 'history'],
        ],
    ]);
}

/**
 * @param array<string, mixed>|list<MockResponse> $responses one body served every time, or a sequence
 */
function mockPrompt(array $responses, int $status = 200): MockClient
{
    return MockClient::global(array_is_list($responses) ? $responses : [
        GetPromptRequest::class => MockResponse::make($responses, $status),
    ]);
}

/**
 * @return list<Response>
 */
function sentPromptRequests(MockClient $mock): array
{
    return array_values(array_filter(
        $mock->getRecordedResponses(),
        static fn (Response $response): bool => $response->getRequest() instanceof GetPromptRequest,
    ));
}

function runDeferred(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

beforeEach(function (): void {
    Cache::flush();
    Context::flush();
    Sleep::fake();
    Config::set('langfuse.prompts.label', null);
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

describe('getting a prompt', function (): void {
    it('returns a text prompt with everything Langfuse sent', function (): void {
        mockPrompt(promptPayload());

        $prompt = prompts()->getPrompt('support/system');

        expect($prompt)->toBeInstanceOf(TextPrompt::class)->toBeInstanceOf(LinkablePrompt::class)
            ->and($prompt->name)->toBe('support/system')
            ->and($prompt->version)->toBe(7)
            ->and($prompt->prompt)->toBe('You are a {{tone}} assistant.')
            ->and($prompt->config)->toBe(['temperature' => 0.2])
            ->and($prompt->labels)->toBe(['production', 'latest'])
            ->and($prompt->tags)->toBe(['support'])
            ->and($prompt->commitMessage)->toBe('Tone as a variable')
            ->and($prompt->isFallback)->toBeFalse()
            ->and($prompt->compile(tone: 'terse'))->toBe('You are a terse assistant.')
            ->and($prompt->variables())->toBe(['tone']);
    });

    it('returns a chat prompt whenever Langfuse serves one, whatever type was asked for', function (): void {
        mockPrompt(chatPayload());

        $prompt = prompts()->getPrompt('support/chat');

        expect($prompt)->toBeInstanceOf(ChatPrompt::class)
            ->and($prompt->prompt)->toBe([
                ['type' => 'message', 'role' => 'system', 'content' => 'You are a {{tone}} assistant.'],
                ['type' => 'placeholder', 'name' => 'history'],
            ])
            ->and($prompt->compile(tone: 'terse', history: [['role' => 'user', 'content' => 'Hi']]))->toBe([
                ['role' => 'system', 'content' => 'You are a terse assistant.'],
                ['role' => 'user', 'content' => 'Hi'],
            ]);
    });

    it('accepts blank prompt text, as Python does, instead of falling back', function (): void {
        mockPrompt(promptPayload(['prompt' => '   ']));

        $prompt = prompts()->getPrompt('support/system', fallback: FALLBACK);

        expect($prompt->prompt)->toBe('   ')
            ->and($prompt->isFallback)->toBeFalse();
    });

    it('asks for neither a version nor a label by default, so Langfuse serves production', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');

        expect(sentPromptRequests($mock)[0]->getPendingRequest()->query()->all())->toBe([]);
    });

    it('asks for the version or label the call names', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system', version: 3);
        prompts()->getPrompt('support/system', label: 'staging');

        [$byVersion, $byLabel] = sentPromptRequests($mock);

        expect($byVersion->getPendingRequest()->query()->all())->toBe(['version' => 3])
            ->and($byLabel->getPendingRequest()->query()->all())->toBe(['label' => 'staging']);
    });

    it('uses an app-wide label only when the call names neither a version nor a label', function (): void {
        Config::set('langfuse.prompts.label', 'staging');
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');
        prompts()->getPrompt('support/system', version: 3);

        [$default, $byVersion] = sentPromptRequests($mock);

        expect($default->getPendingRequest()->query()->all())->toBe(['label' => 'staging'])
            ->and($byVersion->getPendingRequest()->query()->all())->toBe(['version' => 3]);
    });

    it('escapes a folder-nested name into one path segment', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');

        expect(sentPromptRequests($mock)[0]->getPendingRequest()->getUrl())->toEndWith('/api/public/v2/prompts/support%2Fsystem');
    });

    it('rejects the calls Python rejects', function (callable $call, string $message): void {
        expect($call)->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'a version and a label' => [fn () => prompts()->getPrompt('support/system', version: 1, label: 'staging'), 'Cannot specify both version and label at the same time.'],
        'an empty name' => [fn () => prompts()->getPrompt(''), 'Prompt name cannot be empty.'],
    ]);

    it('is reachable through the facade', function (): void {
        mockPrompt(promptPayload());

        expect(Langfuse::getPrompt('support/system')->version)->toBe(7);
    });
});

describe('caching', function (): void {
    it('serves the cached prompt within its TTL without asking again', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');
        $second = prompts()->getPrompt('support/system');

        expect($second->version)->toBe(7);
        $mock->assertSentCount(1);
    });

    it('caches each version and label apart, the default sharing the production label\'s entry', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');
        prompts()->getPrompt('support/system', label: 'production');
        prompts()->getPrompt('support/system', label: 'staging');
        prompts()->getPrompt('support/system', version: 7);

        $mock->assertSentCount(3);
    });

    it('keeps two Langfuse projects sharing one store apart', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');
        Config::set('langfuse.public_key', 'pk-lf-other-project');
        prompts()->getPrompt('support/system');

        $mock->assertSentCount(2);
    });

    it('serves a stale prompt at once and refreshes it after the unit of work', function (): void {
        $mock = mockPrompt([
            MockResponse::make(promptPayload(['version' => 7])),
            MockResponse::make(promptPayload(['version' => 8])),
        ]);

        prompts()->getPrompt('support/system');
        $this->travel(61)->seconds();

        expect(prompts()->getPrompt('support/system')->version)->toBe(7);
        $mock->assertSentCount(1);

        runDeferred();

        expect(prompts()->getPrompt('support/system')->version)->toBe(8);
        $mock->assertSentCount(2);
    });

    it('honours a per-call TTL', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system', cacheTtlSeconds: 300);
        $this->travel(120)->seconds();
        prompts()->getPrompt('support/system', cacheTtlSeconds: 300);
        runDeferred();

        $mock->assertSentCount(1);
    });

    it('fetches on every call when the TTL is 0', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system', cacheTtlSeconds: 0);
        prompts()->getPrompt('support/system', cacheTtlSeconds: 0);

        $mock->assertSentCount(2);
    });

    it('serves no stale prompt when the TTL is 0 and Langfuse fails', function (): void {
        mockPrompt([
            MockResponse::make(promptPayload()),
            ...array_fill(0, 3, MockResponse::make(['message' => 'unavailable'], 503)),
        ]);

        prompts()->getPrompt('support/system');
        $prompt = prompts()->getPrompt('support/system', cacheTtlSeconds: 0, fallback: FALLBACK);

        expect($prompt->isFallback)->toBeTrue();
    });

    it('logs a failed background refresh instead of reporting it, and keeps the stale prompt', function (): void {
        Exceptions::fake();
        Log::spy();
        mockPrompt([
            MockResponse::make(promptPayload()),
            ...array_fill(0, 3, MockResponse::make(['message' => 'unavailable'], 503)),
        ]);

        prompts()->getPrompt('support/system');
        $this->travel(61)->seconds();
        prompts()->getPrompt('support/system');
        runDeferred();

        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => str_contains($message, "'support/system-label:production' could not be refreshed"),
        );
        expect(prompts()->getPrompt('support/system')->version)->toBe(7);
    });

    it('evicts the cached prompt when a refresh finds it deleted', function (): void {
        $mock = mockPrompt([
            MockResponse::make(promptPayload()),
            ...array_fill(0, 3, MockResponse::make(['message' => 'not found'], 404)),
            ...array_fill(0, 3, MockResponse::make(['message' => 'not found'], 404)),
        ]);

        prompts()->getPrompt('support/system');
        $this->travel(61)->seconds();
        prompts()->getPrompt('support/system');
        runDeferred();
        app()->forgetScopedInstances();

        $prompt = prompts()->getPrompt('support/system', fallback: FALLBACK);

        expect($prompt->isFallback)->toBeTrue();
        $mock->assertSentCount(7);
    });

    it('is cleared by clearPromptCache()', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');
        Langfuse::clearPromptCache();
        prompts()->getPrompt('support/system');

        $mock->assertSentCount(2);
    });
});

describe('falling back', function (): void {
    it('serves a text fallback as Python builds it when Langfuse fails', function (): void {
        mockPrompt(['message' => 'unavailable'], 503);

        $prompt = prompts()->getPrompt('support/system', label: 'staging', fallback: 'You are {{tone}}.');

        expect($prompt)->toBeInstanceOf(TextPrompt::class)
            ->and($prompt->isFallback)->toBeTrue()
            ->and($prompt->isFallback())->toBeTrue()
            ->and($prompt->version)->toBe(0)
            ->and($prompt->labels)->toBe(['staging'])
            ->and($prompt->config)->toBe([])
            ->and($prompt->tags)->toBe([])
            ->and($prompt->compile(tone: 'terse'))->toBe('You are terse.');
    });

    it('keeps the requested version on a fallback', function (): void {
        mockPrompt(['message' => 'unavailable'], 503);

        expect(prompts()->getPrompt('support/system', version: 4, fallback: FALLBACK)->version)->toBe(4);
    });

    it('serves a chat fallback', function (): void {
        mockPrompt(['message' => 'unavailable'], 503);

        $prompt = prompts()->getPrompt('support/chat', type: 'chat', fallback: [
            ['role' => 'system', 'content' => 'You are {{tone}}.'],
        ]);

        expect($prompt)->toBeInstanceOf(ChatPrompt::class)
            ->and($prompt->isFallback)->toBeTrue()
            ->and($prompt->compile(tone: 'terse'))->toBe([['role' => 'system', 'content' => 'You are terse.']]);
    });

    it('throws the fetch failure when there is no fallback and nothing cached, as Python does', function (): void {
        mockPrompt(['message' => 'unavailable'], 503);

        expect(fn () => prompts()->getPrompt('support/system'))->toThrow(PromptRequestFailed::class, 'Langfuse answered with status 503.');
    });

    it('treats an empty fallback as none, as Python does', function (): void {
        mockPrompt(['message' => 'unavailable'], 503);

        expect(fn () => prompts()->getPrompt('support/system', fallback: ''))->toThrow(PromptRequestFailed::class);
    });

    it('throws PromptNotFound for a prompt Langfuse does not have', function (): void {
        mockPrompt(['message' => 'not found'], 404);

        expect(fn () => prompts()->getPrompt('support/system'))->toThrow(PromptNotFound::class);
    });

    it('treats a payload that is not a prompt as a failed fetch', function (): void {
        mockPrompt(promptPayload(['version' => 'seven']));

        expect(prompts()->getPrompt('support/system', fallback: FALLBACK)->isFallback)->toBeTrue();
    });

    it('never caches a fallback', function (): void {
        $mock = mockPrompt([
            ...array_fill(0, 3, MockResponse::make(['message' => 'unavailable'], 503)),
            MockResponse::make(promptPayload()),
        ]);

        prompts()->getPrompt('support/system', fallback: FALLBACK);
        app()->forgetScopedInstances();

        expect(prompts()->getPrompt('support/system', fallback: FALLBACK)->isFallback)->toBeFalse();
        $mock->assertSentCount(4);
    });

    it('rejects a fallback of the wrong shape for its type', function (): void {
        expect(fn () => prompts()->getPrompt('support/system', fallback: [['role' => 'system', 'content' => 'x']]))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => prompts()->getPrompt('support/chat', type: 'chat', fallback: [['nope' => true]]))
            ->toThrow(InvalidArgumentException::class);
    });

    it('raises Python\'s not-initialized error without a key, even with a fallback, and never asks Langfuse', function (): void {
        Config::set('langfuse.secret_key', '');
        $mock = mockPrompt(promptPayload());

        expect(fn () => prompts()->getPrompt('support/system', fallback: FALLBACK))
            ->toThrow(SdkNotInitialized::class, 'SDK is not correctly initialized. Check the init logs for more details.')
            ->and(fn () => prompts()->getPrompt('support/system'))->toThrow(SdkNotInitialized::class);
        $mock->assertSentCount(0);
    });
});

describe('fetching', function (): void {
    it('bounds a fetch by langfuse.timeout, not the connector\'s 20 seconds', function (): void {
        Config::set('langfuse.timeout', 3);
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');

        $config = sentPromptRequests($mock)[0]->getPendingRequest()->config();

        expect($config->get('timeout'))->toBe(3.0)
            ->and($config->get('connect_timeout'))->toBe(3.0);
    });

    it('takes a per-call fetch timeout', function (): void {
        $mock = mockPrompt(promptPayload());

        prompts()->getPrompt('support/system', fetchTimeoutSeconds: 1);

        expect(sentPromptRequests($mock)[0]->getPendingRequest()->config()->get('timeout'))->toBe(1.0);
    });

    it('retries any failure twice by default, a second apart', function (int $status): void {
        $mock = mockPrompt(['message' => 'failure'], $status);

        prompts()->getPrompt('support/system', fallback: FALLBACK);

        $mock->assertSentCount(3);
        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(1)->second()]);
    })->with([404, 401, 400]);

    it('retries a 5xx inside each attempt too, as Python\'s API client does under get_prompt', function (): void {
        $mock = mockPrompt(['message' => 'unavailable'], 503);

        prompts()->getPrompt('support/system', fallback: FALLBACK);

        // Three attempts of get_prompt's constant backoff, each one the API client's three tries.
        $mock->assertSentCount(9);
    });

    it('clamps maxRetries to 0..4', function (int $maxRetries, int $attempts): void {
        $mock = mockPrompt(['message' => 'failure'], 401);

        prompts()->getPrompt('support/system', fallback: FALLBACK, maxRetries: $maxRetries);

        $mock->assertSentCount($attempts);
    })->with([[0, 1], [-1, 1], [4, 5], [10, 5]]);

    it('asks a failing Langfuse once per unit of work, however many times instructions() runs', function (): void {
        $mock = mockPrompt(['message' => 'unauthorized'], 401);

        app(LangfusePrompts::class)->resolve('support/system', FALLBACK);
        $second = app(LangfusePrompts::class)->resolve('support/system', FALLBACK);

        expect($second)->toBe(FALLBACK);
        $mock->assertSentCount(3);
    });

    it('asks again in the next unit of work', function (): void {
        $mock = mockPrompt(['message' => 'unauthorized'], 401);

        prompts()->resolve('support/system', FALLBACK);
        app()->forgetScopedInstances();
        prompts()->resolve('support/system', FALLBACK);

        $mock->assertSentCount(6);
    });
});

describe('linking', function (): void {
    it('publishes the served prompt to hidden Context, out of log records', function (): void {
        mockPrompt(promptPayload());

        prompts()->getPrompt('support/system');

        expect(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBe('support/system')
            ->and(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBe(7)
            ->and(Context::all())->toBe([]);
    });

    it('keeps the link out of queued job payloads', function (): void {
        mockPrompt(promptPayload());
        Context::add('request_id', 'synthetic-request');

        prompts()->getPrompt('support/system');

        $hidden = app(\Illuminate\Log\Context\Repository::class)->dehydrate()['hidden'] ?? [];

        expect($hidden)->not->toHaveKey(LangfusePrompts::CONTEXT_PROMPT_NAME)
            ->and($hidden)->not->toHaveKey(LangfusePrompts::CONTEXT_PROMPT_VERSION);
    });

    it('never links a fallback', function (): void {
        mockPrompt([
            MockResponse::make(promptPayload()),
            ...array_fill(0, 3, MockResponse::make(['message' => 'unavailable'], 503)),
        ]);

        prompts()->getPrompt('support/system');
        prompts()->getPrompt('support/other', fallback: FALLBACK);

        expect(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBeNull()
            ->and(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBeNull();
    });
});

describe('resolve(), kept for existing Agents', function (): void {
    it('serves the template text and links it', function (): void {
        mockPrompt(promptPayload());

        expect(prompts()->resolve('support/system', FALLBACK))->toBe('You are a {{tone}} assistant.')
            ->and(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_VERSION))->toBe(7);
    });

    it('falls back on any failure and never throws', function (): void {
        mockPrompt(['message' => 'boom'], 500);

        expect(prompts()->resolve('support/system', FALLBACK))->toBe(FALLBACK)
            ->and(prompts()->resolve('', FALLBACK))->toBe(FALLBACK)
            ->and(prompts()->resolve('support/system', ''))->toBe('')
            ->and(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBeNull();
    });

    it('falls back for a chat prompt, which has no single text', function (): void {
        mockPrompt(chatPayload());

        expect(prompts()->resolve('support/chat', FALLBACK))->toBe(FALLBACK)
            ->and(Context::getHidden(LangfusePrompts::CONTEXT_PROMPT_NAME))->toBeNull();
    });

    it('serves the fallback without reaching Langfuse while a key is missing', function (): void {
        Config::set('langfuse.secret_key', '');
        $mock = mockPrompt(promptPayload());

        expect(prompts()->resolve('support/system', FALLBACK))->toBe(FALLBACK);
        $mock->assertSentCount(0);
    });
});

describe('authoring', function (): void {
    it('creates a text prompt as Python sends it and refetches the cached copy', function (): void {
        $mock = MockClient::global([
            CreatePromptRequest::class => MockResponse::make(promptPayload(['version' => 8])),
            GetPromptRequest::class => MockResponse::make(promptPayload()),
        ]);
        prompts()->getPrompt('support/system');

        $created = Langfuse::createPrompt('support/system', 'You are {{tone}}.', labels: ['production']);
        prompts()->getPrompt('support/system');

        $body = $mock->findResponseByRequest(CreatePromptRequest::class)?->getPendingRequest()->body()?->all();

        expect($created)->toBeInstanceOf(TextPrompt::class)
            ->and($created->version)->toBe(8)
            ->and(json_encode($body))->toBe('{"name":"support\/system","prompt":"You are {{tone}}.","config":{},"labels":["production"]}');
        $mock->assertSentCount(2, GetPromptRequest::class);
    });

    it('creates a chat prompt', function (): void {
        $mock = MockClient::global([CreatePromptRequest::class => MockResponse::make(chatPayload())]);

        $created = prompts()->createPrompt(
            'support/chat',
            [['role' => 'system', 'content' => 'You are {{tone}}.'], ['type' => 'placeholder', 'name' => 'history']],
            tags: ['support'],
            type: 'chat',
            config: ['temperature' => 0.2],
            commitMessage: 'First version',
        );

        $body = $mock->findResponseByRequest(CreatePromptRequest::class)?->getPendingRequest()->body()?->all();

        expect($created)->toBeInstanceOf(ChatPrompt::class)
            ->and($body)->toMatchArray([
                'type' => 'chat',
                'tags' => ['support'],
                'config' => ['temperature' => 0.2],
                'commitMessage' => 'First version',
            ]);
    });

    it('validates the prompt against its type, as Python does', function (): void {
        expect(fn () => prompts()->createPrompt('x', 'text', type: 'chat'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => prompts()->createPrompt('x', [['role' => 'user', 'content' => 'hi']]))->toThrow(InvalidArgumentException::class);
    });

    it('throws when Langfuse refuses the prompt', function (): void {
        MockClient::global([CreatePromptRequest::class => MockResponse::make(['message' => 'invalid'], 400)]);

        expect(fn () => prompts()->createPrompt('support/system', 'x'))->toThrow(PromptRequestFailed::class);
    });

    it('moves labels onto a version and refetches the cached copy', function (): void {
        $mock = MockClient::global([
            UpdatePromptVersionRequest::class => MockResponse::make(promptPayload(['version' => 3])),
            GetPromptRequest::class => MockResponse::make(promptPayload()),
        ]);
        prompts()->getPrompt('support/system');

        $updated = Langfuse::updatePrompt('support/system', 3, ['production']);
        prompts()->getPrompt('support/system');

        $pending = $mock->findResponseByRequest(UpdatePromptVersionRequest::class)?->getPendingRequest();

        expect($updated->version)->toBe(3)
            ->and($pending?->getUrl())->toEndWith('/api/public/v2/prompts/support%2Fsystem/versions/3')
            ->and($pending?->body()?->all())->toBe(['newLabels' => ['production']]);
        $mock->assertSentCount(2, GetPromptRequest::class);
    });
});

describe('the shipped default', function (): void {
    it('has no switch of its own: like Python, it works whenever the keys are set', function (): void {
        expect(packageConfig()['prompts'])->not->toHaveKey('enabled');
    });

    it('ships no app-wide label, so Langfuse serves production as it does for Python', function (): void {
        expect(packageConfig()['prompts']['label'])->toBeNull();
    });
});
