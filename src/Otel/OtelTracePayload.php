<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

use Composer\InstalledVersions;
use Throwable;

final readonly class OtelTracePayload
{
    /**
     * Deliberately not `langfuse-sdk`: that scope is the official SDKs' and switches on server-side
     * behaviour keyed to their versions.
     */
    public const SCOPE_NAME = 'lightit.laravel-langfuse';

    public const SDK_NAME = 'laravel-langfuse';

    /**
     * @param array<int, OtelSpan> $spans
     *
     * @return array<string, mixed>
     */
    public static function wrap(array $spans, string $serviceName): array
    {
        $version = self::sdkVersion();

        return [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => [
                            ['key' => 'service.name', 'value' => ['stringValue' => $serviceName]],
                            ['key' => 'telemetry.sdk.language', 'value' => ['stringValue' => 'php']],
                            ['key' => 'telemetry.sdk.name', 'value' => ['stringValue' => self::SDK_NAME]],
                            ['key' => 'telemetry.sdk.version', 'value' => ['stringValue' => $version]],
                        ],
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => ['name' => self::SCOPE_NAME, 'version' => $version],
                            'spans' => array_map(
                                static fn (OtelSpan $span): array => $span->toArray(),
                                array_values($spans),
                            ),
                        ],
                    ],
                ],
            ],
        ];
    }

    public static function sdkVersion(): string
    {
        try {
            return InstalledVersions::getPrettyVersion('lightit/laravel-langfuse') ?? 'dev';
        } catch (Throwable) {
            return 'dev';
        }
    }
}
