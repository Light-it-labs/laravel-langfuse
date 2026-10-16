<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests\Support\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;

final class TieredAgent implements Agent, HasProviderOptions
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer briefly.';
    }

    public function providerOptions(Lab|string $provider): array
    {
        return ['service_tier' => 'auto', 'reasoning' => ['effort' => 'low']];
    }
}
