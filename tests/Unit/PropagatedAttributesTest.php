<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Illuminate\Support\Facades\Log;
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
            userId: 'usuário',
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
        $attributes = PropagatedAttributes::make(userId: 'u', tags: ['t'], metadata: ['k' => ['nested' => true]], version: '1.4.0');

        expect(PropagatedAttributes::fromArray($attributes->toArray()))->toEqual($attributes);
    });
});
