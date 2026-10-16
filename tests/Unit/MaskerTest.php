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
            ->and($masker->applyToMetadata(['a' => 1, 'b' => 2]))->toBe(['a' => Masker::FALLBACK, 'b' => Masker::FALLBACK]);
    });

    it('fails closed when the mask returns something that is not JSON-encodable', function (): void {
        $masker = new Masker();
        $masker->using(static fn (mixed $data): float => NAN);

        expect($masker->apply('anything'))->toBe(Masker::FALLBACK);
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
