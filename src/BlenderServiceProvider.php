<?php

namespace Maize\Blender;

use Maize\Blender\Commands\BlenderInfoCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class BlenderServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-blender')
            ->hasConfigFile('blender')
            ->hasCommand(BlenderInfoCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->bind(Blender::class, fn ($app) => new Blender((array) $app['config']->get('blender', [])));
    }
}
