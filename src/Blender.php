<?php

declare(strict_types=1);

namespace Maize\Blender;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\UnsupportedFormat;
use Maize\Blender\Storage\DiskBlender;
use Maize\Blender\Support\ConfigValue;
use Maize\Blender\Support\VersionCache;
use Throwable;

class Blender
{
    use Macroable;

    /**
     * Extensions handled by the bundled conversion script.
     *
     * Some formats depend on how Blender was built: USD and Alembic are
     * included in the official builds, Collada (.dae) was removed in Blender 5.0
     * and X3D requires the "Web3D X3D/VRML2" extension since Blender 4.2.
     *
     * @var array<int, string>
     */
    public const array IMPORT_FORMATS = ['blend', 'obj', 'fbx', 'glb', 'gltf', 'stl', 'ply', 'usd', 'usda', 'usdc', 'usdz', 'abc', 'dae', 'x3d', 'wrl'];

    /** @var array<int, string> */
    public const array EXPORT_FORMATS = ['blend', 'obj', 'fbx', 'glb', 'gltf', 'stl', 'ply', 'usd', 'usda', 'usdc', 'usdz', 'abc', 'dae', 'x3d'];

    /** @var array<int, string> */
    public const array THUMBNAIL_FORMATS = ['png', 'jpg', 'jpeg', 'webp'];

    /**
     * Extensions of the video files rendered by `renderVideo()`.
     *
     * @var array<int, string>
     */
    public const array VIDEO_FORMATS = ['mp4', 'mkv', 'mov', 'webm', 'ogv', 'avi'];

    /**
     * Options accepted by `thumbnail()` and their defaults
     * (null means "decided by the output format or the Blender build").
     *
     * @var array<string, mixed>
     */
    public const array THUMBNAIL_OPTIONS = [
        'elevation' => 25,          // camera angle above the horizon, in degrees
        'azimuth' => 35,            // camera angle around the vertical axis, 0 is the front view
        'margin' => 0.08,           // empty space around the model, as a fraction of the image
        'lens' => 50,               // camera focal length, in millimeters
        'engine' => 'CYCLES',       // CYCLES renders on the CPU; EEVEE and Workbench need a GPU
        'samples' => 16,
        'denoise' => null,          // enabled when OpenImageDenoise is available
        'transparent' => null,      // true, except for JPEG
        'quality' => null,          // JPEG/WEBP quality, 0-100
        'lights' => 'auto',         // add lights when the scene has none (true to always add them, false to never)
        'world_color' => null,      // [r, g, b] ambient light color, used when the scene has no world
        'import_options' => [],     // keyword arguments for the import operator
    ];

    /**
     * Options that can be set for each view of `thumbnails()`.
     *
     * @var array<int, string>
     */
    public const array THUMBNAIL_VIEW_OPTIONS = ['elevation', 'azimuth', 'margin', 'lens', 'transparent'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(protected readonly array $config = []) {}

    /**
     * Start a new Blender invocation, without opening any file.
     */
    public function make(): PendingBlender
    {
        return new PendingBlender($this->config);
    }

    /**
     * Start a new Blender invocation that opens the given file.
     */
    public function open(string $file): PendingBlender
    {
        return $this->make()->open($file);
    }

    /**
     * Start a new Blender invocation that runs the given Python script,
     * optionally on the given file.
     *
     * @param  array<int|string, scalar|null>  $arguments
     */
    public function script(string $path, array $arguments = [], ?string $file = null): PendingBlender
    {
        return $this->make()
            ->open($file)
            ->python($path)
            ->withArguments($arguments);
    }

    /**
     * Start a new Blender invocation that runs the given Python code,
     * optionally on the given file.
     *
     * @param  array<int|string, scalar|null>  $arguments
     */
    public function python(string $code, array $arguments = [], ?string $file = null): PendingBlender
    {
        return $this->make()
            ->open($file)
            ->pythonExpression($code)
            ->withArguments($arguments);
    }

    /**
     * Start a render of the given file. Chain `->frame()` or `->animation()`
     * to choose what to render (defaults to the start frame of the scene).
     */
    public function render(string $file): PendingBlender
    {
        return $this->open($file)->frame('+0');
    }

    /**
     * Build the conversion of a 3D file into another format,
     * guessing both formats from the file extensions.
     *
     * Script arguments are emitted as `--name=value`, so paths starting
     * with a dash are never mistaken for options by `argparse`.
     *
     * @param  array<string, mixed>  $exportOptions  Keyword arguments for the Blender export operator.
     * @param  array<string, mixed>  $importOptions  Keyword arguments for the Blender import operator.
     */
    public function conversion(string $input, string $output, array $exportOptions = [], array $importOptions = []): PendingBlender
    {
        InvalidArgument::assertNoNullBytes($input, 'input path');
        InvalidArgument::assertNoNullBytes($output, 'output path');

        $inputExtension = $this->supportedExtension($input, self::IMPORT_FORMATS);
        $this->supportedExtension($output, self::EXPORT_FORMATS);

        $arguments = ['--output' => $output];

        if ($exportOptions !== []) {
            $arguments['--export-options'] = $this->encode($exportOptions);
        }

        if ($inputExtension === 'blend') {
            return $this->script($this->scriptsPath('convert.py'), file: $input)
                ->withArguments($arguments, inline: true);
        }

        $arguments['--input'] = $input;

        if ($importOptions !== []) {
            $arguments['--import-options'] = $this->encode($importOptions);
        }

        return $this->script($this->scriptsPath('convert.py'))
            ->withArguments($arguments, inline: true)
            ->factoryStartup();
    }

    /**
     * Convert a 3D file into another format and return the path of the converted file.
     *
     * @param  array<string, mixed>  $exportOptions
     * @param  array<string, mixed>  $importOptions
     */
    public function convert(string $input, string $output, array $exportOptions = [], array $importOptions = []): string
    {
        $result = $this->conversion($input, $output, $exportOptions, $importOptions)->run()->throw();

        return $this->outputPath($result, $output);
    }

    /**
     * Build the conversion of several 3D files in a single Blender process (Blender starts
     * once): every file is loaded into a fresh scene, or opened for .blend files, and exported.
     * When a conversion fails the next ones still run, then the process fails.
     *
     * @param  array<array-key, mixed>  $files  Input paths and their output paths (`[input => output]`).
     * @param  array<string, mixed>  $exportOptions  Keyword arguments for every Blender export operator.
     * @param  array<string, mixed>  $importOptions  Keyword arguments for every Blender import operator.
     */
    public function conversions(array $files, array $exportOptions = [], array $importOptions = []): PendingBlender
    {
        if ($files === []) {
            throw new InvalidArgumentException('At least one conversion is required.');
        }

        $batch = [];

        foreach ($files as $input => $output) {
            if (! is_string($input) || ! is_string($output)) {
                throw new InvalidArgumentException('Conversions must be given as [input path => output path].');
            }

            InvalidArgument::assertNoNullBytes($input, 'input path');
            InvalidArgument::assertNoNullBytes($output, 'output path');

            $this->supportedExtension($input, self::IMPORT_FORMATS);
            $this->supportedExtension($output, self::EXPORT_FORMATS);

            $batch[] = ['input' => $input, 'output' => $output];
        }

        $outputs = array_column($batch, 'output');

        if (count(array_unique($outputs)) !== count($outputs)) {
            throw new InvalidArgumentException('Every conversion must have a different output path.');
        }

        $arguments = ['--batch' => $this->encode($batch)];

        if ($exportOptions !== []) {
            $arguments['--export-options'] = $this->encode($exportOptions);
        }

        if ($importOptions !== []) {
            $arguments['--import-options'] = $this->encode($importOptions);
        }

        return $this->script($this->scriptsPath('convert.py'))
            ->withArguments($arguments, inline: true)
            ->factoryStartup();
    }

    /**
     * Convert several 3D files in a single Blender process and return the paths of the converted files,
     * keyed by input path. A {@see Exceptions\BlenderProcessFailed} exception is thrown when any conversion fails.
     *
     * @param  array<array-key, mixed>  $files  Input paths and their output paths (`[input => output]`).
     * @param  array<string, mixed>  $exportOptions
     * @param  array<string, mixed>  $importOptions
     * @return array<string, string>
     */
    public function convertMany(array $files, array $exportOptions = [], array $importOptions = []): array
    {
        $result = $this->conversions($files, $exportOptions, $importOptions)->run()->throw();
        $reported = $result->json('conversions', []);
        $converted = [];
        $index = 0;

        foreach ($files as $input => $output) {
            $conversion = is_array($reported) ? ($reported[$index++] ?? null) : null;
            $path = is_array($conversion) ? ($conversion['output'] ?? null) : null;

            $converted[(string) $input] = is_string($path) && $path !== '' ? $path : (is_string($output) ? $output : '');
        }

        return $converted;
    }

    /**
     * Build the render of a thumbnail of a 3D file (any importable format or a .blend):
     * a camera framing all the visible objects is added, along with some lights
     * when the scene has none. The image format is guessed from the output extension.
     *
     * @param  array<string, mixed>  $options  See `THUMBNAIL_OPTIONS`.
     */
    public function thumbnailing(string $input, string $output, int $size = 512, array $options = []): PendingBlender
    {
        $outputExtension = $this->supportedExtension($output, self::THUMBNAIL_FORMATS);
        $options = $this->thumbnailOptions($options);
        $options['transparent'] ??= ! in_array($outputExtension, ['jpg', 'jpeg'], true);

        return $this->thumbnailScene($input, $size, $options)->renderStill($output);
    }

    /**
     * Build the render of several thumbnails of a 3D file, from different points of view,
     * in a single Blender process (the file is loaded once).
     *
     * @param  array<array-key, mixed>  $views  Output paths and their point of view (`[path => [...]]`): `elevation`, `azimuth`,
     *                                          `margin`, `lens` and `transparent` (the `$options` by default).
     * @param  array<string, mixed>  $options  See `THUMBNAIL_OPTIONS`.
     */
    public function thumbnailingViews(string $input, array $views, int $size = 512, array $options = []): PendingBlender
    {
        if ($views === []) {
            throw new InvalidArgumentException('At least one thumbnail view is required.');
        }

        $options = $this->thumbnailOptions($options);
        $rendered = [];

        foreach ($views as $output => $view) {
            if (! is_string($output) || ! is_array($view)) {
                throw new InvalidArgumentException('Thumbnail views must be given as [output path => [elevation, azimuth, ...]].');
            }

            $outputExtension = $this->supportedExtension($output, self::THUMBNAIL_FORMATS);
            $unknown = array_diff_key($view, array_flip(self::THUMBNAIL_VIEW_OPTIONS));

            if ($unknown !== []) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown thumbnail view options [%s]. Supported options: %s.',
                    implode(', ', array_keys($unknown)),
                    implode(', ', self::THUMBNAIL_VIEW_OPTIONS),
                ));
            }

            $view = [...array_intersect_key($options, array_flip(self::THUMBNAIL_VIEW_OPTIONS)), ...$view];

            $rendered[] = [
                'path' => $output,
                'elevation' => ConfigValue::float($view, 'elevation', 25.0),
                'azimuth' => ConfigValue::float($view, 'azimuth', 35.0),
                'margin' => ConfigValue::float($view, 'margin', 0.08),
                'lens' => ConfigValue::float($view, 'lens', 50.0),
                'transparent' => ConfigValue::nullableBool($view, 'transparent') ?? ! in_array($outputExtension, ['jpg', 'jpeg'], true),
            ];
        }

        // The camera and the lights are placed for the first view, then moved for each one.
        $first = $rendered[0];

        return $this->thumbnailScene($input, $size, [...$options, ...array_intersect_key($first, array_flip(['elevation', 'azimuth', 'margin', 'lens']))])
            ->renderViews($rendered);
    }

    /**
     * Render several thumbnails of a 3D file, from different points of view, and return the paths of the images.
     *
     * @param  array<array-key, mixed>  $views  See `thumbnailingViews()`.
     * @param  array<string, mixed>  $options  See `THUMBNAIL_OPTIONS`.
     * @return array<int, string>
     */
    public function thumbnails(string $input, array $views, int $size = 512, array $options = []): array
    {
        $result = $this->thumbnailingViews($input, $views, $size, $options)->run()->throw();
        $reported = $result->json('outputs', []);
        $paths = is_array($reported)
            ? array_values(array_filter(array_map(fn (mixed $view): mixed => is_array($view) ? ($view['output'] ?? null) : null, $reported), is_string(...)))
            : [];

        return count($paths) === count($views) ? $paths : array_values(array_filter(array_keys($views), is_string(...)));
    }

    /**
     * The thumbnail options merged with their defaults.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function thumbnailOptions(array $options): array
    {
        $unknown = array_diff_key($options, self::THUMBNAIL_OPTIONS);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown thumbnail options [%s]. Supported options: %s.',
                implode(', ', array_keys($unknown)),
                implode(', ', array_keys(self::THUMBNAIL_OPTIONS)),
            ));
        }

        return [...self::THUMBNAIL_OPTIONS, ...$options];
    }

    /**
     * The invocation preparing the scene of a thumbnail (camera, lights, render settings), without the render action.
     *
     * @param  array<string, mixed>  $options  The thumbnail options, merged with their defaults.
     */
    protected function thumbnailScene(string $input, int $size, array $options): PendingBlender
    {
        $inputExtension = $this->supportedExtension($input, self::IMPORT_FORMATS);

        if ($size < 1) {
            throw new InvalidArgumentException('The thumbnail size must be at least 1 pixel.');
        }

        $arguments = [
            '--size' => $size,
            '--options' => $this->encode(array_intersect_key($options, array_flip([
                'elevation', 'azimuth', 'margin', 'lens', 'engine', 'lights', 'world_color', 'import_options',
            ]))),
        ];

        if ($inputExtension === 'blend') {
            $pending = $this->script($this->scriptsPath('thumbnail.py'), file: $input)
                ->withArguments($arguments, inline: true);
        } else {
            $pending = $this->script($this->scriptsPath('thumbnail.py'))
                ->withArguments(['--input' => $input, ...$arguments], inline: true)
                ->factoryStartup();
        }

        $pending
            ->resolution($size, $size)
            ->samples(ConfigValue::int($options, 'samples', 16));

        if (($transparent = ConfigValue::nullableBool($options, 'transparent')) !== null) {
            $pending->transparent($transparent);
        }

        if (($denoise = ConfigValue::nullableBool($options, 'denoise')) !== null) {
            $pending->denoise($denoise);
        }

        if (($quality = ConfigValue::nullableInt($options, 'quality')) !== null) {
            $pending->quality($quality);
        }

        return $pending;
    }

    /**
     * Render a thumbnail of a 3D file and return the path of the image.
     *
     * @param  array<string, mixed>  $options  See `THUMBNAIL_OPTIONS`.
     */
    public function thumbnail(string $input, string $output, int $size = 512, array $options = []): string
    {
        $result = $this->thumbnailing($input, $output, $size, $options)->run()->throw();

        return $this->outputPath($result, $output);
    }

    /**
     * Describe the scenes, objects and materials of a file.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $file): array
    {
        InvalidArgument::assertNoNullBytes($file, 'file path');

        if ($this->supportedExtension($file, self::IMPORT_FORMATS) === 'blend') {
            $pending = $this->script($this->scriptsPath('inspect.py'), file: $file);
        } else {
            $pending = $this->script($this->scriptsPath('inspect.py'))
                ->withArguments(['--input' => $file], inline: true)
                ->factoryStartup();
        }

        return ConfigValue::stringKeyed($pending->run()->throw()->json());
    }

    /**
     * Work with files stored on a Laravel filesystem disk: inputs are read from
     * it and produced files are written to it (or to the disk given to `toDisk()`).
     */
    public function disk(string|Filesystem $disk): DiskBlender
    {
        return new DiskBlender($this, $disk, $this->temporaryDirectory());
    }

    /**
     * Read the inputs from the given disk. Chain `->toDisk()` to write
     * the produced files to another disk.
     */
    public function fromDisk(string|Filesystem $disk): DiskBlender
    {
        return $this->disk($disk);
    }

    /**
     * Base directory of the temporary working directories used for disk operations.
     */
    public function temporaryDirectory(): string
    {
        $directory = $this->config['temporary_directory'] ?? null;

        return is_string($directory) && $directory !== '' ? $directory : sys_get_temp_dir();
    }

    /**
     * The installed Blender version (e.g. "4.2.3").
     *
     * It is detected by running `blender --version` once and cached in memory for the
     * whole PHP process (queue workers, Octane), per binary: replacing or upgrading
     * the executable invalidates it. Failures are not cached.
     *
     * @throws BlenderException When the version cannot be detected.
     */
    public function version(): string
    {
        return $this->make()->blenderVersion();
    }

    /**
     * Forget the cached Blender version of the given binary, or of every binary,
     * so that the next call to `version()` runs `blender --version` again.
     */
    public static function flushVersionCache(?string $binary = null): void
    {
        VersionCache::flush($binary);
    }

    /**
     * Whether the configured Blender binary can be executed.
     */
    public function available(): bool
    {
        try {
            $this->version();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function binary(): string
    {
        return ConfigValue::string($this->config, 'binary', 'blender');
    }

    /**
     * Absolute path of the Python scripts bundled with the package.
     */
    public function scriptsPath(string $script = ''): string
    {
        $path = dirname(__DIR__).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'scripts';

        return $script === '' ? $path : $path.DIRECTORY_SEPARATOR.$script;
    }

    /**
     * The output path reported by a bundled script, falling back to the requested one.
     */
    protected function outputPath(BlenderResult $result, string $output): string
    {
        $reported = $result->json('output', $output);

        return is_string($reported) && $reported !== '' ? $reported : $output;
    }

    /**
     * The lowercase extension of the path, which must be one of the given formats.
     *
     * @param  array<int, string>  $formats
     *
     * @throws UnsupportedFormat
     */
    protected function supportedExtension(string $path, array $formats): string
    {
        $extension = $this->extension($path);

        if (! in_array($extension, $formats, true)) {
            throw UnsupportedFormat::forExtension($extension, $formats);
        }

        return $extension;
    }

    protected function extension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected function encode(array $data): string
    {
        return (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
