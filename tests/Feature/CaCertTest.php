<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lightit\Langfuse\LangfuseConnector;
use Lightit\Langfuse\Requests\GetProjectsRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

const CA_PEM = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUFakeLangfuseCaForTests\n-----END CERTIFICATE-----\n";

/**
 * The `verify` option Guzzle receives for a request to Langfuse, or null when none is set.
 */
function sentVerify(): mixed
{
    $verify = null;
    MockClient::destroyGlobal();
    MockClient::global([
        GetProjectsRequest::class => static function (PendingRequest $request) use (&$verify): MockResponse {
            $verify = $request->config()->get('verify');

            return MockResponse::make(['data' => []]);
        },
    ]);

    (new LangfuseConnector())->send(new GetProjectsRequest());

    return $verify;
}

beforeEach(function (): void {
    Config::set('langfuse.host', 'https://10.0.0.200');
    Config::set('langfuse.public_key', 'pk-lf-test');
    Config::set('langfuse.secret_key', 'sk-lf-test');
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('reads LANGFUSE_CA_CERT', function (): void {
    putenv('LANGFUSE_CA_CERT=/etc/ssl/langfuse-ca.pem');

    try {
        expect(packageConfig()['ca_cert'])->toBe('/etc/ssl/langfuse-ca.pem');
    } finally {
        putenv('LANGFUSE_CA_CERT');
    }
});

it('keeps the system CA list when no CA is set', function (?string $value): void {
    Config::set('langfuse.ca_cert', $value);

    expect(sentVerify())->toBeNull();
})->with([null, '', '  ']);

it('trusts a CA given as PEM content', function (): void {
    Config::set('langfuse.ca_cert', CA_PEM);

    $verify = sentVerify();

    expect($verify)->toBeString()
        ->and(file_get_contents($verify))->toBe(CA_PEM);
});

it('writes the same PEM to the same file', function (): void {
    Config::set('langfuse.ca_cert', CA_PEM);

    expect(sentVerify())->toBe(sentVerify());
});

it('trusts a CA given as a file path', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'langfuse-ca-test-');
    file_put_contents($path, CA_PEM);
    Config::set('langfuse.ca_cert', $path);

    try {
        expect(sentVerify())->toBe($path);
    } finally {
        unlink($path);
    }
});

it('warns and keeps the system CA list when the path is not readable', function (): void {
    Log::spy();
    Config::set('langfuse.ca_cert', '/nonexistent/langfuse-ca.pem');

    expect(sentVerify())->toBeNull();
    Log::shouldHaveReceived('warning')->once();
});
