<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Tests\Support\FakePrompt;
use Lightit\Langfuse\Tracing\PropagatedAttributes;

describe('propagated attributes', function (): void {
    it('lets the inner scope win, unions tags and merges metadata', function (): void {
        $outer = PropagatedAttributes::make(userId: 'user-1', tags: ['a', 'b'], metadata: ['feature' => 'inbox', 'tier' => 1]);
        $inner = PropagatedAttributes::make(sessionId: 'session-9', tags: ['b', 'c'], metadata: ['tier' => 2]);

        $merged = $outer->merge($inner);

        expect($merged->userId)->toBe('user-1')
            ->and($merged->sessionId)->toBe('session-9')
            ->and($merged->tags)->toBe(['a', 'b', 'c'])
            ->and($merged->metadata)->toBe(['feature' => 'inbox', 'tier' => 2]);
    });

    it('drops invalid values with a warning instead of throwing', function (): void {
        Log::spy();

        $attributes = PropagatedAttributes::make(
            userId: 12345,
            sessionId: str_repeat('s', 201),
            metadata: ['ok' => 'fine', 'long' => str_repeat('x', 199), 'none' => null],
            environment: 'langfuse-prod',
        );

        expect($attributes->userId)->toBeNull()
            ->and($attributes->sessionId)->toBeNull()
            ->and($attributes->environment)->toBeNull()
            // 199 characters become 201 once JSON-quoted, past the limit.
            ->and($attributes->metadata)->toBe(['ok' => 'fine']);

        Log::shouldHaveReceived('warning')->times(4);
    });

    it('drops a tag that is not a string and keeps the rest, never throwing', function (): void {
        Log::spy();

        $attributes = PropagatedAttributes::make(tags: ['ok', null, 5, ['nested'], 'ok', 'kept']);

        expect($attributes->tags)->toBe(['ok', 'kept']);
        Log::shouldHaveReceived('warning')->times(3);
    });

    it('drops any value of the wrong type with a warning, never throwing', function (): void {
        Log::spy();

        $attributes = PropagatedAttributes::make(
            userId: ['id' => 1],
            sessionId: 42,
            tags: 'not-a-list',
            metadata: 'not-a-map',
            version: 1.5,
            traceName: false,
            environment: 7,
            prompt: 'support/instructions',
        );

        expect($attributes->isEmpty())->toBeTrue();
        Log::shouldHaveReceived('warning')->times(8);
    });

    it('keeps non-ASCII user and session ids, as the Python SDK does', function (): void {
        $attributes = PropagatedAttributes::make(userId: 'jürgen', sessionId: 'sesión-1');

        expect($attributes->userId)->toBe('jürgen')
            ->and($attributes->sessionId)->toBe('sesión-1');
    });

    it('takes a prompt link from a prompt, never from a fallback', function (): void {
        expect(PropagatedAttributes::make(prompt: new FakePrompt('support/instructions', 3)))
            ->promptName->toBe('support/instructions')
            ->promptVersion->toBe(3)
            ->and(PropagatedAttributes::make(prompt: new FakePrompt('support/instructions', 3, fallback: true)))
            ->promptName->toBeNull()
            ->promptVersion->toBeNull();
    });

    it('validates a prompt given as a map as Python does', function (): void {
        Log::spy();

        expect(PropagatedAttributes::make(prompt: ['name' => 'support/instructions', 'version' => '4']))
            ->promptName->toBe('support/instructions')
            ->promptVersion->toBe(4)
            ->and(PropagatedAttributes::make(prompt: ['name' => '', 'version' => 4])->promptName)->toBeNull()
            ->and(PropagatedAttributes::make(prompt: ['name' => 'support/instructions', 'version' => 'v4'])->promptName)->toBeNull()
            ->and(PropagatedAttributes::make(prompt: ['name' => 'support/instructions', 'version' => 4, 'isFallback' => true])->promptName)->toBeNull();

        Log::shouldHaveReceived('warning')->times(2);
    });

    it('lets an inner prompt replace the outer one as a pair', function (): void {
        $outer = PropagatedAttributes::make(prompt: new FakePrompt('outer', 1));

        expect($outer->merge(PropagatedAttributes::make(prompt: new FakePrompt('inner', 2))))
            ->promptName->toBe('inner')->promptVersion->toBe(2)
            ->and($outer->merge(PropagatedAttributes::make(userId: 'u')))
            ->promptName->toBe('outer')->promptVersion->toBe(1);
    });

    it('accepts environments Langfuse accepts', function (string $environment, bool $valid): void {
        expect(PropagatedAttributes::isValidEnvironment($environment))->toBe($valid);
    })->with([
        ['production', true],
        ['staging-2', true],
        ['local_dev', true],
        ['Production', false],
        ['langfuse', false],
        [str_repeat('a', 41), false],
    ]);

    it('survives a round trip through an array, as it does through Context', function (): void {
        $attributes = PropagatedAttributes::make(
            userId: 'u',
            tags: ['t'],
            metadata: ['k' => ['nested' => true]],
            version: '1.4.0',
            prompt: new FakePrompt('support/instructions', 3),
        );

        expect(PropagatedAttributes::fromArray($attributes->toArray()))->toEqual($attributes);
    });
});
