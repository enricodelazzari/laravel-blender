<?php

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
 * @method static string version()
 * @method static bool available()
 * @method static string binary()
 * @method static string scriptsPath(string $script = '')
 *
 * @see \Maize\Blender\Blender
 */
class Blender extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Maize\Blender\Blender::class;
    }
}
