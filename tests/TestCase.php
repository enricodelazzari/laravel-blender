<?php

namespace Maize\Blender\Tests;

use Maize\Blender\BlenderServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [
            BlenderServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('blender.binary', env('BLENDER_BINARY', 'blender'));
    }
}
