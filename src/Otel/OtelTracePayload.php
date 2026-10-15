<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

final readonly class OtelTracePayload
{
    public const SCOPE_NAME = 'lightit.laravel-langfuse';

    /**
     * @param array<int, OtelSpan> $spans
     *
     * @return array<string, mixed>
     */
    public static function wrap(array $spans, string $serviceName): array
    {
        return [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => [
                            ['key' => 'service.name', 'value' => ['stringValue' => $serviceName]],
                        ],
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => ['name' => self::SCOPE_NAME],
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
}
