<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Unit;

use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelSpan;
use Lightit\Langfuse\Otel\OtelStatusCode;
use Lightit\Langfuse\Otel\OtelTimestamp;
use Lightit\Langfuse\Otel\OtelTracePayload;

describe('OTLP identifiers', function (): void {
    it('encodes a trace id as 32 lowercase hex characters', function (): void {
        expect(OtelIds::traceId())->toMatch('/^[0-9a-f]{32}$/');
    });

    it('encodes a span id as 16 lowercase hex characters', function (): void {
        expect(OtelIds::spanId())->toMatch('/^[0-9a-f]{16}$/');
    });

    it('does not repeat ids', function (): void {
        expect(OtelIds::traceId())->not->toBe(OtelIds::traceId());
    });

    it('derives a seeded trace id exactly as the Python SDK does', function (): void {
        // hashlib.sha256(b'order-A-1001').digest()[:16].hex()
        expect(OtelIds::traceIdFromSeed('order-A-1001'))->toBe('778dab4112683ffb976dfff1d7f333c9');
    });

    it('rejects ids Langfuse would store as garbage', function (): void {
        expect(OtelIds::isTraceId(str_repeat('0', 32)))->toBeFalse()
            ->and(OtelIds::isTraceId('4BF92F3577B34DA6A3CE929D0E0E4736'))->toBeFalse()
            ->and(OtelIds::isSpanId('00f067aa0ba902b7'))->toBeTrue();
    });
});

describe('OTLP timestamps', function (): void {
    it('renders nanoseconds as a digits-only string, never in exponent form', function (): void {
        $nanos = OtelTimestamp::now()->toNanoString();

        expect($nanos)->toBeString()
            ->and($nanos)->toMatch('/^\d+$/')
            ->and($nanos)->not->toContain('e')
            ->and($nanos)->not->toContain('.');
    });

    it('keeps full nanosecond width so the value survives BigInt parsing', function (): void {
        expect(strlen(OtelTimestamp::now()->toNanoString()))->toBe(19);
    });

    it('parses back from its nanosecond string and renders ISO 8601 in UTC', function (): void {
        $timestamp = OtelTimestamp::fromNanoString('1789689601500000123');

        expect($timestamp->toNanoString())->toBe('1789689601500000123')
            ->and($timestamp->toIso8601())->toBe('2026-09-18T00:00:01.500000Z');
    });

    it('survives a json round trip as a string', function (): void {
        $encoded = (string) json_encode(['startTimeUnixNano' => OtelTimestamp::now()->toNanoString()]);

        expect($encoded)->toContain('"startTimeUnixNano":"');
    });
});

describe('OTLP span encoding', function (): void {
    $span = static fn (string|null $parentSpanId = null, array $attributes = [], OtelStatusCode $status = OtelStatusCode::Unset): array => (new OtelSpan(
        traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
        spanId: '00f067aa0ba902b7',
        parentSpanId: $parentSpanId,
        name: 'example.action',
        startTimeUnixNano: '1789689600000000000',
        endTimeUnixNano: '1789689601500000000',
        attributes: $attributes,
        statusCode: $status,
    ))->toArray();

    it('omits parentSpanId entirely on a root span', function () use ($span): void {
        expect($span())->not->toHaveKey('parentSpanId');
    });

    it('never emits an all-zeros parent id', function () use ($span): void {
        expect((string) json_encode($span()))->not->toContain('0000000000000000');
    });

    it('includes parentSpanId on a child span', function () use ($span): void {
        expect($span('aaaaaaaaaaaaaaaa'))->toHaveKey('parentSpanId', 'aaaaaaaaaaaaaaaa');
    });

    it('uses lowerCamelCase keys only', function () use ($span): void {
        expect(array_keys($span('aaaaaaaaaaaaaaaa')))
            ->toContain('traceId', 'spanId', 'parentSpanId', 'startTimeUnixNano', 'endTimeUnixNano');

        expect((string) json_encode($span()))
            ->not->toContain('trace_id')
            ->not->toContain('start_time_unix_nano');
    });

    it('encodes attributes as a list of key/value entries, never a map', function () use ($span): void {
        $attributes = $span(attributes: ['langfuse.observation.type' => 'generation'])['attributes'];

        expect($attributes)->toBe([
            ['key' => 'langfuse.observation.type', 'value' => ['stringValue' => 'generation']],
        ]);
    });

    it('encodes an int attribute as a decimal string', function () use ($span): void {
        $attributes = $span(attributes: ['tokens' => 4096])['attributes'];

        expect($attributes[0]['value'])->toBe(['intValue' => '4096']);
        expect((string) json_encode($attributes))->toContain('"intValue":"4096"');
    });

    it('encodes a float attribute as a json number and a bool as a json bool', function () use ($span): void {
        $attributes = $span(attributes: ['duration' => 12.5, 'failed_over' => true])['attributes'];

        expect($attributes[0]['value'])->toBe(['doubleValue' => 12.5])
            ->and($attributes[1]['value'])->toBe(['boolValue' => true]);
    });

    it('encodes an array attribute as arrayValue values', function () use ($span): void {
        $attributes = $span(attributes: ['langfuse.trace.tags' => ['evaluation']])['attributes'];

        expect($attributes[0]['value'])->toBe([
            'arrayValue' => ['values' => [['stringValue' => 'evaluation']]],
        ]);
    });

    it('omits status when unset and uses the integer enum when set', function () use ($span): void {
        expect($span())->not->toHaveKey('status');
        expect($span(status: OtelStatusCode::Error)['status']['code'])->toBe(2);
        expect((string) json_encode($span(status: OtelStatusCode::Error)))
            ->not->toContain('STATUS_CODE_ERROR');
    });
});

describe('OTLP payload envelope', function (): void {
    it('wraps spans in the resourceSpans/scopeSpans envelope', function (): void {
        $payload = OtelTracePayload::wrap([
            new OtelSpan(
                traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
                spanId: '00f067aa0ba902b7',
                parentSpanId: null,
                name: 'example.action',
                startTimeUnixNano: '1789689600000000000',
                endTimeUnixNano: '1789689601500000000',
            ),
        ], 'example-app');

        expect($payload)->toHaveKey('resourceSpans')
            ->and($payload['resourceSpans'][0])->toHaveKeys(['resource', 'scopeSpans'])
            ->and($payload['resourceSpans'][0]['scopeSpans'][0]['spans'])->toHaveCount(1)
            ->and($payload['resourceSpans'][0]['resource']['attributes'][0])
            ->toBe(['key' => 'service.name', 'value' => ['stringValue' => 'example-app']]);

        expect($payload['resourceSpans'][0]['scopeSpans'][0]['scope']['name'])
            ->toBe('lightit.laravel-langfuse')
            ->not->toStartWith('langfuse-sdk');

        expect((string) json_encode($payload))
            ->not->toContain('resource_spans')
            ->not->toContain('scope_spans');
    });
});
