<?php

declare(strict_types=1);

namespace Maize\Blender\Storage;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Traits\Macroable;
use Maize\Blender\Blender;

/**
 * Run Blender on files stored on Laravel filesystem disks.
 *
 * Inputs are streamed from the source disk into a unique temporary
 * directory, Blender runs on local paths, every produced file is streamed
 * to the target disk and the temporary directory is always deleted.
 */
class DiskBlender
{
    use Macroable;

    protected Filesystem $source;

    protected Filesystem $target;

    protected string $sourceName;

    protected string $targetName;

    /** @var array<int, string> */
    protected array $extraInputs = [];

    public function __construct(
        protected readonly Blender $blender,
        string|Filesystem $disk,
        protected string $temporaryDirectory,
    ) {
        [$this->source, $this->sourceName] = $this->resolveDisk($disk);
        $this->target = $this->source;
        $this->targetName = $this->sourceName;
    }

    /**
     * Read the inputs from the given disk.
     */
    public function fromDisk(string|Filesystem $disk): static
    {
        $clone = clone $this;
        [$clone->source, $clone->sourceName] = $this->resolveDisk($disk);

        return $clone;
    }

    /**
     * Write the produced files to the given disk (defaults to the source disk).
     */
    public function toDisk(string|Filesystem $disk): static
    {
        $clone = clone $this;
        [$clone->target, $clone->targetName] = $this->resolveDisk($disk);

        return $clone;
    }

    /**
     * Also download these files (or directories) of the source disk, e.g. the
     * textures referenced by a .blend file or the .bin of a .gltf file.
     * They keep their path, so relative references keep working.
     *
     * @param  array<int, string>|string  $paths
     */
    public function with(array|string $paths): static
    {
        $clone = clone $this;
        array_push($clone->extraInputs, ...(array) $paths);

        return $clone;
    }

    /**
     * Use another base directory for the temporary working directories.
     */
    public function temporaryDirectory(string $path): static
    {
        $clone = clone $this;
        $clone->temporaryDirectory = $path;

        return $clone;
    }

    /**
     * Convert a file of the source disk and store the result on the target disk.
     * Every file written by the exporter (e.g. the .bin and the textures of a
     * .gltf) is uploaded next to the output path.
     *
     * @param  array<string, mixed>  $exportOptions
     * @param  array<string, mixed>  $importOptions
     * @return string The output path on the target disk.
     */
    public function convert(string $input, string $output, array $exportOptions = [], array $importOptions = []): string
    {
        return $this->process($input, function (Workspace $workspace) use ($input, $output, $exportOptions, $importOptions): string {
            $this->blender->convert($workspace->input($input), $workspace->output($output), $exportOptions, $importOptions);

            return Workspace::normalize($output);
        });
    }

    /**
     * Convert several files of the source disk in a single Blender process and store the results
     * on the target disk (along with every file written by the exporters).
     *
     * @param  array<string, string>  $files  Input and output paths on the disks (`[input => output]`).
     * @param  array<string, mixed>  $exportOptions
     * @param  array<string, mixed>  $importOptions
     * @return array<string, string> The output paths on the target disk, keyed by input path.
     */
    public function convertMany(array $files, array $exportOptions = [], array $importOptions = []): array
    {
        return $this->process(array_keys($files), function (Workspace $workspace) use ($files, $exportOptions, $importOptions): array {
            $local = [];

            foreach ($files as $input => $output) {
                $local[$workspace->input($input)] = $workspace->output($output);
            }

            $this->blender->convertMany($local, $exportOptions, $importOptions);

            return array_map(Workspace::normalize(...), $files);
        });
    }

    /**
     * Describe the scenes, objects and materials of a file of the source disk.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $input): array
    {
        return $this->process($input, function (Workspace $workspace) use ($input): array {
            $info = $this->blender->inspect($workspace->input($input));

            if (array_key_exists('file', $info)) {
                $info['file'] = Workspace::normalize($input);
            }

            return $info;
        });
    }

    /**
     * Render a thumbnail of a file of the source disk and write the image to
     * the given path of the target disk; returns that path.
     *
     * @param  array<string, mixed>  $options  See `Blender::THUMBNAIL_OPTIONS`.
     */
    public function thumbnail(string $input, string $output, int $size = 512, array $options = []): string
    {
        return $this->process($input, function (Workspace $workspace) use ($input, $output, $size, $options): string {
            $this->blender->thumbnail($workspace->input($input), $workspace->output($output), $size, $options);

            return Workspace::normalize($output);
        });
    }

    /**
     * Start a render of a file of the source disk. Paths given to `->output()`
     * are paths of the target disk (use `#` as frame number placeholder).
     */
    public function render(string $file): PendingDiskRender
    {
        return new PendingDiskRender($this, $this->blender->render($file), $file);
    }

    /**
     * Download the inputs (and the files given to `with()`) into a new
     * temporary workspace, run the callback, upload every file written in
     * the workspace output directory to the target disk and delete the
     * workspace, even when the callback throws.
     *
     * Use `$workspace->input($diskPath)` and `$workspace->output($diskPath)`
     * to get the local paths to give to Blender.
     *
     * @template TReturn
     *
     * @param  array<int, string>|string  $inputs
     * @param  Closure(Workspace): TReturn  $callback
     * @return TReturn
     */
    public function process(array|string $inputs, Closure $callback): mixed
    {
        $workspace = new Workspace($this->temporaryDirectory);

        try {
            foreach ([...(array) $inputs, ...$this->extraInputs] as $path) {
                $workspace->download($this->source, $path, $this->sourceName);
            }

            $result = $callback($workspace);

            $workspace->upload($this->target);

            return $result;
        } finally {
            $workspace->delete();
        }
    }

    public function blender(): Blender
    {
        return $this->blender;
    }

    public function sourceDisk(): Filesystem
    {
        return $this->source;
    }

    public function targetDisk(): Filesystem
    {
        return $this->target;
    }

    /**
     * @return array{0: Filesystem, 1: string}
     */
    protected function resolveDisk(string|Filesystem $disk): array
    {
        return is_string($disk)
            ? [Storage::disk($disk), $disk]
            : [$disk, $disk::class];
    }
}
