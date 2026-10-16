<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Lightit\Langfuse\Tracing\Sampler;

describe('trace id ratio sampling', function (): void {
    it('keeps everything at 1 and nothing at 0', function (): void {
        $traceId = 'ffffffffffffffffffffffffffffffff';

        expect(Sampler::keeps($traceId, 1.0))->toBeTrue()
            ->and(Sampler::keeps('00000000000000000000000000000001', 0.0))->toBeFalse();
    });

    it('decides on the low 64 bits against round(rate * 2^64), like OpenTelemetry', function (): void {
        // At 0.5 the bound is exactly 2^63.
        expect(Sampler::keeps('ffffffffffffffff7fffffffffffffff', 0.5))->toBeTrue()
            ->and(Sampler::keeps('00000000000000008000000000000000', 0.5))->toBeFalse();
    });

    it('ignores the high 64 bits', function (): void {
        expect(Sampler::keeps('00000000000000000000000000000010', 0.25))
            ->toBe(Sampler::keeps('ffffffffffffffff0000000000000010', 0.25));
    });

    it('compares exactly at the low half of the bound', function (): void {
        // 0.25 * 2^64 = 0x4000000000000000.
        expect(Sampler::keeps('00000000000000003fffffffffffffff', 0.25))->toBeTrue()
            ->and(Sampler::keeps('00000000000000004000000000000000', 0.25))->toBeFalse();
    });

    it('is deterministic for the same id', function (): void {
        $traceId = bin2hex(random_bytes(16));

        expect(Sampler::keeps($traceId, 0.3))->toBe(Sampler::keeps($traceId, 0.3));
    });
});
