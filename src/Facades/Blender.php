<?php

declare(strict_types=1);

namespace Maize\Blender\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Maize\Blender\PendingBlender make()
 * @method static \Maize\Blender\PendingBlender open(string $file)
 * @method static \Maize\Blender\PendingBlender script(string $path, array $arguments = [], ?string $file = null)
 * @method static \Maize\Blender\PendingBlender python(string $code, array $arguments = [], ?string $file = null)
 * @method static \Maize\Blender\PendingBlender render(string $file)
 * @method static \Maize\Blender\PendingBlender conversion(string $input, string $output, array $exportOptions = [], array $importOptions = [])
 * @method static string convert(string $input, string $output, array $exportOptions = [], array $importOptions = [])
 * @method static array inspect(string $file)
 * @method static \Maize\Blender\Storage\DiskBlender disk(string|\Illuminate\Contracts\Filesystem\Filesystem $disk)
 * @method static \Maize\Blender\Storage\DiskBlender fromDisk(string|\Illuminate\Contracts\Filesystem\Filesystem $disk)
 * @method static string temporaryDirectory()
 * @method static string version()
 * @method static bool available()
 * @method static string binary()
 * @method static string scriptsPath(string $script = '')
 *
 * @see \Maize\Blender\Blender
 */
final class Blender extends Facade
{
    #[\Override]
    protected static function getFacadeAccessor(): string
    {
        return \Maize\Blender\Blender::class;
    }
}
