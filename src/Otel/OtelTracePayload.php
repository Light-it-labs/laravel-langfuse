<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

use Composer\InstalledVersions;
use Lightit\Langfuse\Support\EventSerializer;
use Lightit\Langfuse\Support\Settings;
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
        $resource = [
            ['key' => 'service.name', 'value' => ['stringValue' => $serviceName]],
            ['key' => 'telemetry.sdk.language', 'value' => ['stringValue' => 'php']],
            ['key' => 'telemetry.sdk.name', 'value' => ['stringValue' => self::SDK_NAME]],
            ['key' => 'telemetry.sdk.version', 'value' => ['stringValue' => $version]],
        ];

        // The client's own environment and release, as the Python SDK stamps its resource.
        foreach ([LangfuseAttributes::ENVIRONMENT => Settings::environment(), LangfuseAttributes::RELEASE => Settings::release()] as $key => $value) {
            if ($value !== null) {
                $resource[] = ['key' => $key, 'value' => ['stringValue' => EventSerializer::scrub($value)]];
            }
        }

        return [
            'resourceSpans' => [
                [
                    'resource' => ['attributes' => $resource],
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
