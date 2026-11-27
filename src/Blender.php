<?php

declare(strict_types=1);

namespace Maize\Blender;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Traits\Macroable;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\UnsupportedFormat;
use Maize\Blender\Storage\DiskBlender;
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

        $inputExtension = $this->extension($input);
        $outputExtension = $this->extension($output);

        if (! in_array($inputExtension, self::IMPORT_FORMATS, true)) {
            throw UnsupportedFormat::forExtension($inputExtension, self::IMPORT_FORMATS);
        }

        if (! in_array($outputExtension, self::EXPORT_FORMATS, true)) {
            throw UnsupportedFormat::forExtension($outputExtension, self::EXPORT_FORMATS);
        }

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

        return (string) $result->json('output', $output);
    }

    /**
     * Describe the scenes, objects and materials of a file.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $file): array
    {
        InvalidArgument::assertNoNullBytes($file, 'file path');

        $extension = $this->extension($file);

        if (! in_array($extension, self::IMPORT_FORMATS, true)) {
            throw UnsupportedFormat::forExtension($extension, self::IMPORT_FORMATS);
        }

        $pending = $extension === 'blend'
            ? $this->script($this->scriptsPath('inspect.py'), file: $file)
            : $this->script($this->scriptsPath('inspect.py'))->withArguments(['--input' => $file], inline: true)->factoryStartup();

        return (array) $pending->run()->throw()->json();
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
     */
    public function version(): string
    {
        $result = $this->make()->timeout(60)->pendingProcess()->run([$this->binary(), '--version']);

        if (! $result->successful() || preg_match('/Blender\s+(\d+\.\d+(?:\.\d+)?)/', $result->output(), $matches) !== 1) {
            throw new BlenderException(sprintf(
                'Unable to detect the Blender version using the binary [%s]. %s',
                $this->binary(),
                trim($result->errorOutput() ?: $result->output()),
            ));
        }

        return $matches[1];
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
        return (string) ($this->config['binary'] ?? 'blender');
    }

    /**
     * Absolute path of the Python scripts bundled with the package.
     */
    public function scriptsPath(string $script = ''): string
    {
        $path = dirname(__DIR__).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'scripts';

        return $script === '' ? $path : $path.DIRECTORY_SEPARATOR.$script;
    }

    protected function extension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function encode(array $data): string
    {
        return (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
