<?php

declare(strict_types=1);

namespace Maize\Blender\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Maize\Blender\BlenderResult;
use Maize\Blender\Support\ConfigValue;
use Maize\Blender\Testing\BlenderFake;

/**
 * @method static \Maize\Blender\PendingBlender make()
 * @method static \Maize\Blender\PendingBlender open(string $file)
 * @method static \Maize\Blender\PendingBlender script(string $path, array<int|string, scalar|null> $arguments = [], ?string $file = null)
 * @method static \Maize\Blender\PendingBlender python(string $code, array<int|string, scalar|null> $arguments = [], ?string $file = null)
 * @method static \Maize\Blender\PendingBlender render(string $file)
 * @method static \Maize\Blender\PendingBlender conversion(string $input, string $output, array<string, mixed> $exportOptions = [], array<string, mixed> $importOptions = [])
 * @method static string convert(string $input, string $output, array<string, mixed> $exportOptions = [], array<string, mixed> $importOptions = [])
 * @method static \Maize\Blender\PendingBlender conversions(array<array-key, mixed> $files, array<string, mixed> $exportOptions = [], array<string, mixed> $importOptions = [])
 * @method static array<string, string> convertMany(array<array-key, mixed> $files, array<string, mixed> $exportOptions = [], array<string, mixed> $importOptions = [])
 * @method static \Maize\Blender\PendingBlender thumbnailing(string $input, string $output, int $size = 512, array<string, mixed> $options = [])
 * @method static string thumbnail(string $input, string $output, int $size = 512, array<string, mixed> $options = [])
 * @method static \Maize\Blender\PendingBlender thumbnailingViews(string $input, array<string, array<string, mixed>> $views, int $size = 512, array<string, mixed> $options = [])
 * @method static array<int, string> thumbnails(string $input, array<string, array<string, mixed>> $views, int $size = 512, array<string, mixed> $options = [])
 * @method static array<string, mixed> inspect(string $file)
 * @method static \Maize\Blender\Storage\DiskBlender disk(string|\Illuminate\Contracts\Filesystem\Filesystem $disk)
 * @method static \Maize\Blender\Storage\DiskBlender fromDisk(string|\Illuminate\Contracts\Filesystem\Filesystem $disk)
 * @method static string temporaryDirectory()
 * @method static string version()
 * @method static void flushVersionCache(?string $binary = null)
 * @method static bool available()
 * @method static string binary()
 * @method static string scriptsPath(string $script = '')
 * @method static \Maize\Blender\Testing\BlenderFake preventStrayInvocations(bool $prevent = true)
 * @method static \Maize\Blender\Testing\BlenderFake fakeVersion(string $version)
 * @method static array<int, \Maize\Blender\Testing\RecordedInvocation> recorded(?\Closure $callback = null)
 * @method static void assertRan(\Closure|string $callback)
 * @method static void assertRanTimes(\Closure|string $callback, int $times = 1)
 * @method static void assertNotRan(\Closure|string $callback)
 * @method static void assertNothingRan()
 * @method static void assertRendered(?string $file = null, ?\Closure $callback = null)
 * @method static void assertRenderedVideo(?string $file = null, ?string $output = null)
 * @method static void assertConverted(string $input, string $output)
 * @method static void assertInspected(string $file)
 * @method static void assertThumbnailed(string $input, ?string $output = null)
 * @method static void assertScriptRan(string $path)
 *
 * @see \Maize\Blender\Blender
 */
final class Blender extends Facade
{
    /**
     * Replace Blender with a fake that records every invocation instead of running it.
     *
     * @param  array<string, mixed>|Closure|null  $results  Fake results by pattern (opened file, script, command line) or a closure receiving the invocation.
     */
    public static function fake(array|Closure|null $results = null): BlenderFake
    {
        $fake = new BlenderFake(ConfigValue::stringKeyed(self::$app?->make('config')->get('blender', [])), $results);

        self::swap($fake);

        return $fake;
    }

    /**
     * Build a fake Blender result, to be used with `Blender::fake()`.
     *
     * @param  array<int, string>  $savedFiles
     */
    public static function result(string $output = '', string $errorOutput = '', int $exitCode = 0, mixed $json = null, array $savedFiles = []): BlenderResult
    {
        return BlenderFake::result($output, $errorOutput, $exitCode, $json, $savedFiles);
    }

    #[\Override]
    protected static function getFacadeAccessor(): string
    {
        return \Maize\Blender\Blender::class;
    }
}
