<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\E2e;

use Lightit\Langfuse\Tests\E2e\Support\LangfuseApi;

it('parses a strict body as is', function (): void {
    expect(LangfuseApi::decode('{"input":"C:\\\\dir","quote":"a\\"b"}'))->toBe(['input' => 'C:\\dir', 'quote' => 'a"b']);
});

it('repairs a body with a bare backslash, as 4.59.0 can return it', function (): void {
    expect(LangfuseApi::decode('{"input":"C:\\dir\\x","regex":"\\d+","ok":"\\n"}'))
        ->toBe(['input' => 'C:\\dir\\x', 'regex' => '\\d+', 'ok' => "\n"]);
});

it('normalises a read-back row into the fake\'s shape', function (): void {
    $row = [
        'id' => 'b0155bd5afd10072', 'traceId' => str_repeat('a', 32), 'parentObservationId' => null,
        'name' => 'root', 'type' => 'AGENT', 'level' => 'DEFAULT', 'statusMessage' => '', 'version' => '',
        'environment' => 'default', 'input' => '{"a":1}', 'output' => 'plain', 'model' => '',
        'metadata' => ['own' => 1, 'scope.name' => 'x', 'resourceAttributes.service.name' => 'y', 'attributes.user.id' => 'z'],
        'startTime' => '2026-10-16T13:32:40.481Z', 'endTime' => '2026-10-16T13:32:40.482Z', 'completionStartTime' => null,
    ];

    expect(LangfuseApi::normalise($row))->toMatchArray([
        'type' => 'agent',
        'statusMessage' => null,
        'version' => null,
        'input' => ['a' => 1],
        'output' => 'plain',
        'model' => null,
        'metadata' => ['own' => 1],
        'startTime' => '2026-10-16T13:32:40.481Z',
    ]);
});
