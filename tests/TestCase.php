<?php

declare(strict_types=1);

namespace Maize\Blender\Tests;

use Maize\Blender\Blender;
use Maize\Blender\BlenderServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The detected versions are cached for the whole PHP process: start every test from scratch.
        Blender::flushVersionCache();
    }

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
