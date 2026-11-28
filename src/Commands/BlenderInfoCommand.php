<?php

declare(strict_types=1);

namespace Maize\Blender\Commands;

use Illuminate\Console\Command;
use Maize\Blender\Blender;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Support\ConfigValue;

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

        $config = ConfigValue::stringKeyed(config('blender'));
        $timeout = ConfigValue::nullableInt($config, 'timeout');
        $threads = ConfigValue::nullableInt($config, 'threads');

        $this->components->twoColumnDetail('Binary', $blender->binary());
        $this->components->twoColumnDetail('Version', $version);
        $this->components->twoColumnDetail('Timeout', $timeout ? $timeout.'s' : 'none');
        $this->components->twoColumnDetail('Threads', $threads ? (string) $threads : 'all');
        $this->components->twoColumnDetail('Factory startup', ConfigValue::bool($config, 'factory_startup', false) ? 'yes' : 'no');
        $this->components->twoColumnDetail('Auto-exec scripts', ConfigValue::bool($config, 'allow_autoexec', false) ? '<fg=yellow>enabled</>' : 'disabled');

        return self::SUCCESS;
    }
}
