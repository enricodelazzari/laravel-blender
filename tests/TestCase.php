<?php

declare(strict_types=1);

namespace Maize\Blender\Tests;

use Maize\Blender\BlenderServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [
            BlenderServiceProvider::class,
        ];
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        config()->set('blender.binary', env('BLENDER_BINARY', 'blender'));
    }
}
