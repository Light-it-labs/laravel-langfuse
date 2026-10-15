<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Tests;

use Laravel\Ai\AiServiceProvider;
use Lightit\Langfuse\LangfuseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            LangfuseServiceProvider::class,
        ];
    }
}
