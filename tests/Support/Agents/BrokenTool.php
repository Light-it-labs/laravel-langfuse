<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RuntimeException;

final class BrokenTool implements Tool
{
    public function description(): string
    {
        return 'Always fails.';
    }

    public function handle(Request $request): string
    {
        throw new RuntimeException('The order service is down.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
