<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Support\Settings;

describe('lenient settings', function (): void {
    it('falls back to the default for a value that is not a number in range, warning once per key', function (): void {
        Log::spy();
        Config::set('langfuse.sample_rate', 'abc');

        expect(Settings::number('langfuse.sample_rate', 1.0, 0.0, 1.0))->toBe(1.0)
            ->and(Settings::number('langfuse.sample_rate', 1.0, 0.0, 1.0))->toBe(1.0);

        Config::set('langfuse.flush_at', 0);
        expect(Settings::number('langfuse.flush_at', 512, 1))->toBe(512.0);

        Log::shouldHaveReceived('warning')->twice();
    });

    it('reads numeric strings the env hands over', function (): void {
        Config::set('langfuse.sample_rate', '0.25');

        expect(Settings::number('langfuse.sample_rate', 1.0, 0.0, 1.0))->toBe(0.25);
    });

    it('reads flags given as strings, and defaults a nonsense flag', function (): void {
        Config::set('langfuse.capture_content', 'false');
        expect(Settings::flag('langfuse.capture_content', true))->toBeFalse();

        Config::set('langfuse.capture_content', 'maybe');
        expect(Settings::flag('langfuse.capture_content', false))->toBeFalse();
    });

    it('defaults text that is not text', function (): void {
        Config::set('langfuse.queue', ['default']);

        expect(Settings::text('langfuse.queue', 'default'))->toBe('default');
    });
});
