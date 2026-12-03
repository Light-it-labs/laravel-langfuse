<?php

declare(strict_types=1);

use Illuminate\Support\Env;

return [
    // As in the Python SDK, tracing is on unless LANGFUSE_TRACING_ENABLED reads "false" in any case
    // ("0" and "" keep it on), and off anyway while either key is missing.
    'tracing_enabled' => strtolower((string) Env::getRepository()->get('LANGFUSE_TRACING_ENABLED')) !== 'false',
    // LANGFUSE_BASE_URL, then the older LANGFUSE_HOST, then Langfuse Cloud, as the Python SDK reads it.
    'host' => env('LANGFUSE_BASE_URL') ?: (env('LANGFUSE_HOST') ?: 'https://cloud.langfuse.com'),
    'public_key' => env('LANGFUSE_PUBLIC_KEY', ''),
    'secret_key' => env('LANGFUSE_SECRET_KEY', ''),
    // Sent as given, as in the Python SDK; unset, Langfuse files traces under "default".
    'environment' => env('LANGFUSE_TRACING_ENVIRONMENT'),
    // Else the commit the CI or host exposes, checked in the Python SDK's order.
    'release' => env('LANGFUSE_RELEASE') ?: (env('RENDER_GIT_COMMIT')
        ?? env('CI_COMMIT_SHA')
        ?? env('CIRCLE_SHA1')
        ?? env('SOURCE_VERSION')
        ?? env('TRAVIS_COMMIT')
        ?? env('GIT_COMMIT')
        ?? env('GITHUB_SHA')
        ?? env('BITBUCKET_COMMIT')
        ?? env('BUILD_SOURCEVERSION')
        ?? env('DRONE_COMMIT_SHA')),
    // Logs each export and the spans in it at debug level; on only for "true" in any case, as in Python.
    'debug' => strtolower((string) Env::getRepository()->get('LANGFUSE_DEBUG')) === 'true',
    // Per trace and deterministic from the trace id, so every part of a trace shares the verdict.
    // Numeric settings are read leniently: a value that isn't a number in range falls back to its
    // default with a warning, rather than being cast ("abc" would otherwise sample nothing).
    'sample_rate' => env('LANGFUSE_SAMPLE_RATE', 1.0),
    // On by default, as in the Python SDK. Turn it off when prompts or completions can carry
    // personal or regulated data: traces then keep their structure, timings, tokens, cost and errors.
    'capture_content' => env('LANGFUSE_CAPTURE_CONTENT', true),
    // An invokable class run over every observation's input, output and metadata before it is
    // recorded; Langfuse::mask() registers a closure instead.
    'mask' => null,
    // "deferred" sends after the response (or at the end of a job or command); "queue" hands each
    // batch to ExportTracesJob.
    'export' => env('LANGFUSE_EXPORT', 'deferred'),
    'queue' => env('LANGFUSE_QUEUE', 'default'),
    'flush_at' => env('LANGFUSE_FLUSH_AT', 512),
    'flush_interval' => env('LANGFUSE_FLUSH_INTERVAL', 5),
    'timeout' => env('LANGFUSE_TIMEOUT', 5),
    // After a failed export, skip exports this long (shared through the cache) so an unhealthy
    // Langfuse costs one timeout per pause rather than one per request or job. 0 disables it.
    'export_pause_seconds' => env('LANGFUSE_EXPORT_PAUSE_SECONDS', 30),
    // A private CA to trust for requests to Langfuse, as PEM content or a file path. Unset, the
    // system CA list applies; set, only this CA is trusted.
    'ca_cert' => env('LANGFUSE_CA_CERT'),
    // Sent with every request to Langfuse, replacing a default header of the same name in any case
    // (a proxy's auth header, say).
    'additional_headers' => [],
    // Relative to the host; the Python SDK's default when unset.
    'otel_traces_export_path' => env('LANGFUSE_OTEL_TRACES_EXPORT_PATH'),
    // "gzip" or "none", in any case; the first valid value wins, else gzip, as in the Python SDK.
    'otel_compression' => [
        env('LANGFUSE_OTEL_COMPRESSION'),
        env('OTEL_EXPORTER_OTLP_TRACES_COMPRESSION'),
        env('OTEL_EXPORTER_OTLP_COMPRESSION'),
    ],
    // The largest export request, measured before compression; a positive integer, else 64 MiB.
    'otel_max_batch_size_bytes' => env('LANGFUSE_OTEL_MAX_BATCH_SIZE_BYTES'),
    // The resource's service.name and extra attributes, read as OpenTelemetry reads them for the
    // Python SDK; without a service name it is "unknown_service:" and the PHP binary's name.
    'otel_service_name' => env('OTEL_SERVICE_NAME'),
    'otel_resource_attributes' => env('OTEL_RESOURCE_ATTRIBUTES'),
    // OpenTelemetry's span attribute limit, which metadata is trimmed to as in the Python SDK; the
    // first one set wins, else 128, and "unset" lifts it.
    'otel_span_attribute_count_limit' => [
        env('OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT'),
        env('OTEL_ATTRIBUTE_COUNT_LIMIT'),
    ],
    'prompts' => [
        // Used when a call names neither a version nor a label; unset, Langfuse serves "production".
        'label' => env('LANGFUSE_PROMPTS_LABEL'),
        // The Python SDK's default cache TTL, overridable per call.
        'fresh_seconds' => env('LANGFUSE_PROMPT_CACHE_DEFAULT_TTL_SECONDS', env('LANGFUSE_PROMPTS_FRESH_SECONDS', 60)),
        // How long an expired prompt may still be served while Langfuse can't refresh it. Python
        // keeps it for the life of the process; a shared cache store needs a ceiling.
        'stale_seconds' => env('LANGFUSE_PROMPTS_STALE_SECONDS', 86_400),
    ],
];
