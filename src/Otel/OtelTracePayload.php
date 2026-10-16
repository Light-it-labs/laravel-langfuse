<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

use Lightit\Langfuse\Support\EventSerializer;
use Lightit\Langfuse\Support\Settings;

/**
 * The OTLP envelope, identified exactly as the Python SDK identifies its own: Langfuse keys how it
 * reads metadata to the scope name, the SDK name and the SDK version, so presenting as Python 5
 * is what makes it process these spans the way it processes Python's.
 */
final readonly class OtelTracePayload
{
    public const SCOPE_NAME = 'langfuse-sdk';

    public const SDK_NAME = 'python';

    /**
     * The Langfuse Python SDK release this package mirrors.
     */
    public const SDK_VERSION = '5.0.2';

    /**
     * The OpenTelemetry Python SDK that Langfuse 5.0.2 runs on, as its resource reports it.
     */
    public const OTEL_SDK_VERSION = '1.45.1';

    /**
     * @param array<int, OtelSpan> $spans
     *
     * @return array<string, mixed>
     */
    public static function wrap(array $spans): array
    {
        return [
            'resourceSpans' => [
                [
                    'resource' => ['attributes' => self::resource()],
                    'scopeSpans' => [
                        [
                            'scope' => [
                                'name' => self::SCOPE_NAME,
                                'version' => self::SDK_VERSION,
                                'attributes' => [
                                    ['key' => 'public_key', 'value' => ['stringValue' => Settings::text('langfuse.public_key')]],
                                ],
                            ],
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

    /**
     * Python's `Resource.create()`: OpenTelemetry's SDK attributes, then OTEL_RESOURCE_ATTRIBUTES
     * and OTEL_SERVICE_NAME, then the client's environment and release; `service.name` falls back
     * to "unknown_service:" and the interpreter's name.
     *
     * @return list<array{key: string, value: array{stringValue: string}}>
     */
    private static function resource(): array
    {
        $attributes = [
            'telemetry.sdk.language' => 'python',
            'telemetry.sdk.name' => 'opentelemetry',
            'telemetry.sdk.version' => self::OTEL_SDK_VERSION,
        ];

        foreach (explode(',', Settings::text('langfuse.otel_resource_attributes')) as $item) {
            if (! str_contains($item, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $item, 2);
            $attributes[trim($key)] = rawurldecode(trim($value));
        }

        $serviceName = Settings::text('langfuse.otel_service_name');

        if ($serviceName !== '') {
            $attributes['service.name'] = $serviceName;
        }

        foreach (['langfuse.environment' => Settings::environment(), 'langfuse.release' => Settings::release()] as $key => $value) {
            if ($value !== null) {
                $attributes[$key] = $value;
            }
        }

        if (($attributes['service.name'] ?? '') === '') {
            $attributes['service.name'] = 'unknown_service:' . basename(PHP_BINARY);
        }

        $resource = [];

        foreach ($attributes as $key => $value) {
            $resource[] = ['key' => $key, 'value' => ['stringValue' => EventSerializer::scrub($value)]];
        }

        return $resource;
    }
}
