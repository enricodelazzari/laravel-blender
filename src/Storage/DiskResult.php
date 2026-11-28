<?php

declare(strict_types=1);

namespace Maize\Blender\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use Maize\Blender\BlenderResult;

/**
 * The result of a Blender run on files stored on a disk: `savedFiles()`
 * returns paths of the target disk. Every other method of BlenderResult
 * is forwarded.
 *
 * @mixin BlenderResult
 */
final readonly class DiskResult
{
    /**
     * @param  array<int, string>  $savedFiles
     */
    public function __construct(
        private BlenderResult $result,
        private Filesystem $disk,
        private array $savedFiles,
    ) {}

    /**
     * Paths of the files written by Blender, on the target disk.
     *
     * @return array<int, string>
     */
    public function savedFiles(): array
    {
        return $this->savedFiles;
    }

    /**
     * The target disk the files have been uploaded to.
     */
    public function disk(): Filesystem
    {
        return $this->disk;
    }

    /**
     * The underlying result (its `savedFiles()` are the deleted temporary paths).
     */
    public function result(): BlenderResult
    {
        return $this->result;
    }

    /**
     * @return $this
     */
    public function throw(?callable $callback = null): static
    {
        $this->result->throw($callback);

        return $this;
    }

    /**
     * @return $this
     */
    public function throwIf(bool $condition, ?callable $callback = null): static
    {
        return $condition ? $this->throw($callback) : $this;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->result->{$method}(...$parameters);
    }
}
