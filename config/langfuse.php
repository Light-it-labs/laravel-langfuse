<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('LANGFUSE_ENABLED', false),
    'host' => env('LANGFUSE_HOST', 'https://langfuse.lightitlabs.com'),
    'public_key' => env('LANGFUSE_PUBLIC_KEY', ''),
    'secret_key' => env('LANGFUSE_SECRET_KEY', ''),
    // Prompts and completions can carry PHI, so sending them is opt-in per project; off still
    // traces timings, tokens and errors.
    'capture_content' => (bool) env('LANGFUSE_CAPTURE_CONTENT', false),
    'queue' => env('LANGFUSE_QUEUE', 'default'),
    // Prompt management puts Langfuse in the request path, unlike tracing, so it is gated
    // separately: off means Agents use the instructions compiled into the build.
    'prompts' => [
        'enabled' => (bool) env('LANGFUSE_PROMPTS_ENABLED', false),
        'label' => env('LANGFUSE_PROMPTS_LABEL', 'production'),
        'fresh_seconds' => (int) env('LANGFUSE_PROMPTS_FRESH_SECONDS', 60),
        'stale_seconds' => (int) env('LANGFUSE_PROMPTS_STALE_SECONDS', 86_400),
    ],
];
