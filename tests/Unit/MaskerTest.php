<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Lightit\Langfuse\Tracing\Masker;
use RuntimeException;

describe('masking', function (): void {
    it('passes data through when no mask is registered', function (): void {
        expect((new Masker())->apply(['secret' => 'x']))->toBe(['secret' => 'x']);
    });

    it('applies the registered mask', function (): void {
        $masker = new Masker();
        $masker->using(static fn (mixed $data): mixed => is_string($data) ? str_replace('[DOB]', '***', $data) : $data);

        expect($masker->apply('Born on [DOB].'))->toBe('Born on ***.');
    });

    it('fails closed when the mask throws', function (): void {
        $masker = new Masker();
        $masker->using(static fn (mixed $data): never => throw new RuntimeException('boom'));

        expect($masker->apply('anything'))->toBe(Masker::FALLBACK)
            ->and($masker->applyToMetadata(['a' => 1, 'b' => 2]))->toBe([Masker::WHOLE_METADATA => Masker::FALLBACK]);
    });

    it('keeps a masked value JSON cannot hold, which the serializer encodes as Python does', function (): void {
        $masker = new Masker();
        $masker->using(static fn (mixed $data): float => NAN);

        expect($masker->apply('anything'))->toBeNan();
    });

    it('keeps metadata that is not a map whole, and skips null values of a map after masking', function (): void {
        $masker = new Masker();

        expect($masker->applyToMetadata([1, null, 2]))->toBe([Masker::WHOLE_METADATA => [1, null, 2]])
            ->and($masker->applyToMetadata(['a' => null, 'b' => 1]))->toBe(['b' => 1]);

        $masker->using(static fn (mixed $data): string => 'redacted');

        expect($masker->applyToMetadata(['a' => 1]))->toBe([Masker::WHOLE_METADATA => 'redacted']);
    });

    it('never sees null', function (): void {
        $calls = 0;
        $masker = new Masker();
        $masker->using(static function (mixed $data) use (&$calls): mixed {
            $calls++;

            return $data;
        });

        $masker->apply(null);
        $masker->applyToMetadata([]);

        expect($calls)->toBe(0);
    });
});
