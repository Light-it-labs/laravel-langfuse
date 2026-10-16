<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Otel;

/**
 * One OTLP span, rendered to the exact JSON shape Langfuse's receiver reads. That receiver is a
 * `JSON.parse` plus direct property access rather than a protojson decoder, so the lowerCamelCase
 * key names below are a hard requirement — snake_case is silently read as `undefined` and the
 * whole export is rejected.
 */
final readonly class OtelSpan
{
    /**
     * `SPAN_KIND_INTERNAL`, which the Python SDK's spans all carry.
     */
    public const int KIND_INTERNAL = 1;

    /**
     * @param array<string, string|int|float|bool|array<int, string>> $attributes
     */
    public function __construct(
        private string $traceId,
        private string $spanId,
        private string|null $parentSpanId,
        private string $name,
        private string $startTimeUnixNano,
        private string $endTimeUnixNano,
        private array $attributes = [],
        private OtelStatusCode $statusCode = OtelStatusCode::Unset,
        private string|null $statusMessage = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $span = [
            'traceId' => $this->traceId,
            'spanId' => $this->spanId,
            'name' => $this->name,
            'kind' => self::KIND_INTERNAL,
            'startTimeUnixNano' => $this->startTimeUnixNano,
            'endTimeUnixNano' => $this->endTimeUnixNano,
            'attributes' => self::encodeAttributes($this->attributes),
        ];

        // An all-zeros parent id is truthy to the receiver and would hang the span off a parent
        // that does not exist, so a root span omits the key outright.
        if ($this->parentSpanId !== null) {
            $span['parentSpanId'] = $this->parentSpanId;
        }

        if ($this->statusCode !== OtelStatusCode::Unset) {
            $span['status'] = array_filter(
                ['code' => $this->statusCode->value, 'message' => $this->statusMessage],
                static fn (mixed $value): bool => $value !== null,
            );
        }

        return $span;
    }

    /**
     * What a debug log line may say about the span: never its attributes, which can carry content.
     *
     * @return array{name: string, traceId: string, spanId: string, parentSpanId: string|null}
     */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'traceId' => $this->traceId,
            'spanId' => $this->spanId,
            'parentSpanId' => $this->parentSpanId,
        ];
    }

    /**
     * @param array<string, string|int|float|bool|array<int, string>> $attributes
     *
     * @return array<int, array<string, mixed>>
     */
    private static function encodeAttributes(array $attributes): array
    {
        $encoded = [];

        foreach ($attributes as $key => $value) {
            $encoded[] = ['key' => $key, 'value' => self::encodeValue($value)];
        }

        return $encoded;
    }

    /**
     * @param string|int|float|bool|array<int, string> $value
     *
     * @return array<string, mixed>
     */
    private static function encodeValue(string|int|float|bool|array $value): array
    {
        return match (true) {
            is_bool($value) => ['boolValue' => $value],
            // int64 carries the same decimal-string rule as the nanosecond timestamps.
            is_int($value) => ['intValue' => (string) $value],
            is_float($value) => ['doubleValue' => $value],
            is_array($value) => ['arrayValue' => [
                'values' => array_map(
                    static fn (string $item): array => ['stringValue' => $item],
                    array_values($value),
                ),
            ]],
            default => ['stringValue' => $value],
        };
    }
}
