<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final class LookupOrder implements Tool
{
    public function description(): string
    {
        return 'Looks up an order by its number.';
    }

    public function handle(Request $request): string
    {
        return json_encode(['order' => $request['order'], 'status' => 'in transit'], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['order' => $schema->string()->required()];
    }
}
