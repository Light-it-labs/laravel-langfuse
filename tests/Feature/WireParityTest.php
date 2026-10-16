<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\Export\HttpExporter;
use Lightit\Langfuse\Otel\OtelIds;
use Lightit\Langfuse\Otel\OtelTracePayload;
use Lightit\Langfuse\Requests\ExportTracesRequest;
use Lightit\Langfuse\Testing\LangfuseFake;
use Lightit\Langfuse\Tracing\Masker;
use Lightit\Langfuse\Tracing\Observation;
use Lightit\Langfuse\Tracing\ObservationLevel;
use Lightit\Langfuse\Tracing\ObservationType;
use Lightit\Langfuse\Tracing\PropagatedAttributes;
use Lightit\Langfuse\Tracing\RemoteParent;
use Lightit\Langfuse\Tracing\SpanEncoder;
use Lightit\Langfuse\Tracing\Tracer;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;

/**
 * @return array<string, mixed>
 */
function wireAttributes(Observation $observation): array
{
    $attributes = [];

    foreach ((new SpanEncoder('testing', null))->encode($observation)->toArray()['attributes'] as $attribute) {
        $attributes[$attribute['key']] = reset($attribute['value']);
    }

    return $attributes;
}

beforeEach(function (): void {
    Config::set('langfuse.environment', 'testing');

    $this->fake = LangfuseFake::install();
    $this->tracer = app(Tracer::class);
});

describe('values the Python serializer would send', function (): void {
    it('encodes NaN, big ints and plain dates in content and metadata as Python does', function (): void {
        $observation = $this->tracer->startObservation(
            'calc',
            input: ['ratio' => NAN, 'id' => 2 ** 60],
            metadata: ['at' => new DateTimeImmutable('2024-01-02 03:04:05.123456', new DateTimeZone('UTC'))],
        );
        $observation->end();

        expect(wireAttributes($observation))
            ->toHaveKey('langfuse.observation.input', '{"ratio":"NaN","id":"1152921504606846976"}')
            ->toHaveKey('langfuse.observation.metadata.at', '"2024-01-02T03:04:05.123456Z"');
    });

    it('keeps a masked NaN instead of masking the whole field', function (): void {
        app(Masker::class)->using(static fn (mixed $data): mixed => is_array($data) ? [...$data, 'score' => NAN] : $data);

        $observation = $this->tracer->startObservation('scored', input: ['q' => 'hi']);
        $observation->end();

        expect(wireAttributes($observation))->toHaveKey('langfuse.observation.input', '{"q":"hi","score":"NaN"}');
    });

    it('never drops a span for invalid UTF-8', function (): void {
        Config::set('langfuse.host', 'http://langfuse.test');
        $mock = MockClient::global([ExportTracesRequest::class => MockResponse::make([], 200)]);
        Log::spy();

        $observation = $this->tracer->startObservation("bad \xe2\x9c name", input: "half a check \xe2\x9c");
        $observation->update(metadata: ['raw' => "\xff"], statusMessage: "broken \xff", level: ObservationLevel::Error);
        $observation->end();

        app(HttpExporter::class)->export([(new SpanEncoder('testing', null))->encode($observation)]);

        $mock->assertSent(function (ExportTracesRequest $request, Response $response): bool {
            $pending = $response->getPendingRequest();
            assert($pending instanceof PendingRequest);
            $body = json_decode((string) gzdecode((string) $pending->body()?->all()), true, flags: JSON_THROW_ON_ERROR);
            $span = $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
            $attributes = array_column(array_map(
                static fn (array $attribute): array => ['key' => $attribute['key'], 'value' => reset($attribute['value'])],
                $span['attributes'],
            ), 'value', 'key');

            return $span['name'] === "bad \u{FFFD} name"
                && $span['status']['message'] === "broken \u{FFFD}"
                && $attributes['langfuse.observation.input'] === '"<not serializable bytes>"'
                && $attributes['langfuse.observation.metadata.raw'] === '"<not serializable bytes>"';
        });
        Log::shouldNotHaveReceived('warning');
        MockClient::destroyGlobal();
    });
});

describe('metadata that is not a map', function (): void {
    it('sends a list as one bare metadata attribute', function (): void {
        $observation = $this->tracer->startObservation('listed', metadata: [1, null, 'a']);
        $observation->end();

        expect(wireAttributes($observation))
            ->toHaveKey('langfuse.observation.metadata', '[1,null,"a"]')
            ->not->toHaveKey('langfuse.observation.metadata.0');
    });

    it('sends a mask result that is not a map as one bare metadata attribute', function (): void {
        app(Masker::class)->using(static fn (mixed $data): mixed => is_array($data) && isset($data['ssn']) ? 'redacted' : $data);

        $observation = $this->tracer->startObservation('masked', metadata: ['ssn' => 'x']);
        $observation->end();

        expect(wireAttributes($observation))
            ->toHaveKey('langfuse.observation.metadata', '"redacted"')
            ->not->toHaveKey('langfuse.observation.metadata.masked');
    });

    it('keeps map keys next to the bare value, as Python writes both', function (): void {
        $observation = $this->tracer->startObservation('both', metadata: ['a', 'b']);
        $observation->update(metadata: ['k' => 'v']);
        $observation->end();

        expect(wireAttributes($observation))
            ->toHaveKey('langfuse.observation.metadata', '["a","b"]')
            ->toHaveKey('langfuse.observation.metadata.k', '"v"');
    });
});

describe('root markers', function (): void {
    it('marks a parentless root as the app root, and not its children', function (): void {
        $root = $this->tracer->startObservation('root');
        $child = $this->tracer->withActive($root, fn () => $this->tracer->startObservation('child'));
        $child->end();
        $root->end();

        expect(wireAttributes($root))
            ->toHaveKey('langfuse.internal.is_app_root', true)
            ->not->toHaveKey('langfuse.internal.as_root')
            ->and(wireAttributes($child))
            ->not->toHaveKey('langfuse.internal.is_app_root')
            ->not->toHaveKey('langfuse.internal.as_root');
    });

    it('marks an observation placed by an explicit trace id as the root, with or without a parent', function (): void {
        $traceId = OtelIds::traceId();
        $withParent = $this->tracer->startObservation('remote-child', traceId: $traceId, parentObservationId: 'aaaaaaaaaaaaaaaa');
        $withoutParent = $this->tracer->startObservation('remote-no-parent', traceId: $traceId);
        $withParent->end();
        $withoutParent->end();

        foreach ([$withParent, $withoutParent] as $observation) {
            expect(wireAttributes($observation))
                ->toHaveKey('langfuse.internal.as_root', true)
                ->toHaveKey('langfuse.internal.is_app_root', true);
        }
    });

    it('leaves a queued job continuing a trace marker-free', function (): void {
        $this->tracer->continueTrace(
            new RemoteParent(OtelIds::traceId(), 'aaaaaaaaaaaaaaaa', true),
            PropagatedAttributes::none(),
        );

        $job = $this->tracer->startObservation('job');
        $job->end();

        expect(wireAttributes($job))
            ->not->toHaveKey('langfuse.internal.is_app_root')
            ->not->toHaveKey('langfuse.internal.as_root');
    });
});

describe('smaller wire details', function (): void {
    it('sends a level given explicitly, DEFAULT included, and none when never given', function (): void {
        $explicit = $this->tracer->startObservation('explicit');
        $explicit->update(level: ObservationLevel::Default);
        $explicit->end();
        $implicit = $this->tracer->startObservation('implicit');
        $implicit->end();

        expect(wireAttributes($explicit))->toHaveKey('langfuse.observation.level', 'DEFAULT')
            ->and(wireAttributes($implicit))->not->toHaveKey('langfuse.observation.level');
    });

    it('drops the newest metadata keys past 128 attributes, keeping a slot for each core key', function (): void {
        Log::spy();
        $metadata = [];

        for ($i = 0; $i < 200; $i++) {
            $metadata["k{$i}"] = $i;
        }

        $observation = $this->tracer->startObservation('wide', metadata: $metadata);
        $observation->end();
        $attributes = wireAttributes($observation);
        $kept = array_filter(array_keys($attributes), static fn (string $key): bool => str_starts_with($key, 'langfuse.observation.metadata.'));

        // type, environment and is_app_root are written; level, status message, version, input and
        // output keep a slot each.
        expect($kept)->toHaveCount(128 - 3 - 5)
            ->and($attributes)->toHaveKey('langfuse.observation.metadata.k119')
            ->not->toHaveKey('langfuse.observation.metadata.k120');
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'Dropped 80 metadata key(s)')
            && str_contains($message, 'k120, k121, k122, k123, k124'));
    });

    it('reads the limit from OpenTelemetry\'s variables, span-specific first, and lifts it for "unset"', function (array $limits, int|null $expected): void {
        Config::set('langfuse.otel_span_attribute_count_limit', $limits);
        $metadata = [];

        for ($i = 0; $i < 200; $i++) {
            $metadata["k{$i}"] = $i;
        }

        $observation = $this->tracer->startObservation('wide', metadata: $metadata);
        $observation->end();
        $kept = array_filter(array_keys(wireAttributes($observation)), static fn (string $key): bool => str_starts_with($key, 'langfuse.observation.metadata.'));

        expect($kept)->toHaveCount($expected ?? 200);
    })->with([
        'span limit' => [['40', '90'], 40 - 3 - 5],
        'global limit' => [[null, '90'], 90 - 3 - 5],
        'unset' => [['unset', '90'], null],
        'empty is unset' => [['', '50'], 50 - 3 - 5],
    ]);

    it('sends every span as an internal span', function (): void {
        $observation = $this->tracer->startObservation('kind');
        $observation->end();

        expect((new SpanEncoder('testing', null))->encode($observation)->toArray())->toHaveKey('kind', 1);
    });
});

describe("the Python SDK's identity", function (): void {
    it('sends the resource, scope and headers langfuse==5.0.2 sends', function (): void {
        Config::set('langfuse.public_key', 'pk-lf-identity');
        Config::set('langfuse.otel_service_name', null);
        Config::set('langfuse.otel_resource_attributes', 'deployment.region=eu%2Dwest,team=ai');

        $payload = OtelTracePayload::wrap([]);
        $resource = array_combine(array_column($payload['resourceSpans'][0]['resource']['attributes'], 'key'), array_column(array_column($payload['resourceSpans'][0]['resource']['attributes'], 'value'), 'stringValue'));

        expect($resource)->toMatchArray([
            'telemetry.sdk.language' => 'python',
            'telemetry.sdk.name' => 'opentelemetry',
            'telemetry.sdk.version' => '1.45.1',
            'deployment.region' => 'eu-west',
            'team' => 'ai',
            'service.name' => 'unknown_service:' . basename(PHP_BINARY),
        ])->and($payload['resourceSpans'][0]['scopeSpans'][0]['scope'])->toBe([
            'name' => 'langfuse-sdk',
            'version' => '5.0.2',
            'attributes' => [['key' => 'public_key', 'value' => ['stringValue' => 'pk-lf-identity']]],
        ]);
    });

    it('takes service.name from OTEL_SERVICE_NAME', function (): void {
        Config::set('langfuse.otel_service_name', 'billing-api');

        $keys = array_column(OtelTracePayload::wrap([])['resourceSpans'][0]['resource']['attributes'], 'value', 'key');

        expect($keys['service.name'])->toBe(['stringValue' => 'billing-api']);
    });
});
