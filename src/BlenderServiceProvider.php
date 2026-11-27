<?php

declare(strict_types=1);

namespace Maize\Blender;

use Illuminate\Contracts\Foundation\Application;
use Maize\Blender\Commands\BlenderInfoCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class BlenderServiceProvider extends PackageServiceProvider
{
    #[\Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-blender')
            ->hasConfigFile('blender')
            ->hasCommand(BlenderInfoCommand::class);
    }

    #[\Override]
    public function packageRegistered(): void
    {
        $this->app->bind(Blender::class, fn (Application $app): Blender => new Blender((array) $app->make('config')->get('blender', [])));
    }
}
