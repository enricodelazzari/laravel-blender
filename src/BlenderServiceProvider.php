<?php

declare(strict_types=1);

namespace Maize\Blender;

use Illuminate\Contracts\Foundation\Application;
use Maize\Blender\Commands\BlenderInfoCommand;
use Maize\Blender\Commands\BlenderPruneCommand;
use Maize\Blender\Support\ConfigValue;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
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
            ->hasCommands([BlenderInfoCommand::class, BlenderPruneCommand::class])
            ->hasInstallCommand(fn (InstallCommand $command) => $command
                ->publishConfigFile()
                ->askToStarRepoOnGitHub('maize-tech/laravel-blender')
                ->endWith(fn (InstallCommand $command) => $command->call('blender:info')));
    }

    #[\Override]
    public function packageRegistered(): void
    {
        $this->app->bind(Blender::class, fn (Application $app): Blender => new Blender(
            ConfigValue::stringKeyed($app->make('config')->get('blender', [])),
        ));
    }
}
