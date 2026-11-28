<?php

declare(strict_types=1);

namespace Maize\Blender\Commands;

use Illuminate\Console\Command;
use Maize\Blender\Blender;
use Maize\Blender\Exceptions\BlenderException;

final class BlenderInfoCommand extends Command
{
    public $signature = 'blender:info
        {--fresh : Detect the Blender version again instead of using the cached one}';

    public $description = 'Check that Blender is installed and show the configuration in use';

    public function handle(Blender $blender): int
    {
        if ($this->option('fresh')) {
            $blender::flushVersionCache($blender->binary());
        }

        try {
            $version = $blender->version();
        } catch (BlenderException $e) {
            $this->components->error($e->getMessage());
            $this->line('  Set the <comment>BLENDER_BINARY</comment> environment variable to the path of the Blender executable.');

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Binary', $blender->binary());
        $this->components->twoColumnDetail('Version', $version);
        $this->components->twoColumnDetail('Timeout', ($timeout = config('blender.timeout')) ? $timeout.'s' : 'none');
        $this->components->twoColumnDetail('Threads', (string) (config('blender.threads') ?: 'all'));
        $this->components->twoColumnDetail('Factory startup', config('blender.factory_startup') ? 'yes' : 'no');
        $this->components->twoColumnDetail('Auto-exec scripts', config('blender.allow_autoexec') ? '<fg=yellow>enabled</>' : 'disabled');

        return self::SUCCESS;
    }
}
