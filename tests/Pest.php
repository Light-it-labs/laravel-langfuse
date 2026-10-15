<?php

declare(strict_types=1);

use Lightit\Langfuse\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * The config file as a fresh project inherits it, before any env or Config::set override.
 *
 * @return array<string, mixed>
 */
function packageConfig(): array
{
    return require __DIR__ . '/../config/langfuse.php';
}
