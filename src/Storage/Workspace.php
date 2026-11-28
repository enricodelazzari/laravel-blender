<?php

declare(strict_types=1);

namespace Maize\Blender\Storage;

use FilesystemIterator;
use Illuminate\Contracts\Filesystem\Filesystem;
use InvalidArgumentException;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\FileNotFoundOnDisk;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use SplFileInfo;
use Throwable;

/**
 * A unique temporary directory where files of a disk are downloaded,
 * Blender runs on local paths and produced files are collected before
 * being uploaded to the target disk.
 *
 * Disk paths are mirrored under `input/` and `output/`, so relative
 * references between files (e.g. textures of a .blend or the .bin of a
 * .gltf) keep working.
 */
final class Workspace
{
    /**
     * Prefix of the workspace directories, used by `blender:prune` to find leftovers.
     */
    public const string PREFIX = 'blender-';

    private readonly TemporaryDirectory $directory;

    private readonly string $root;

    public function __construct(string $temporaryDirectory)
    {
        try {
            // deleteWhenDestroyed() is a safety net: delete() is called explicitly in a `finally`.
            $this->directory = (new TemporaryDirectory($temporaryDirectory))
                ->name(self::PREFIX.bin2hex(random_bytes(10)))
                ->permission(0o755)
                ->deleteWhenDestroyed()
                ->create();
        } catch (Throwable $e) {
            throw new BlenderException(sprintf('Unable to create a temporary directory in [%s]: %s', $temporaryDirectory, $e->getMessage()), previous: $e);
        }

        $this->root = $this->directory->path();

        foreach ([$this->inputDirectory(), $this->outputDirectory()] as $directory) {
            $this->ensureDirectory($directory);
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public function inputDirectory(): string
    {
        return $this->root.DIRECTORY_SEPARATOR.'input';
    }

    public function outputDirectory(): string
    {
        return $this->root.DIRECTORY_SEPARATOR.'output';
    }

    /**
     * Local path of a file downloaded from the source disk.
     */
    public function input(string $diskPath): string
    {
        return $this->inputDirectory().DIRECTORY_SEPARATOR.self::localPath($diskPath);
    }

    /**
     * Local path where Blender should write a file that will be uploaded
     * to the given path of the target disk. Its directory is created.
     */
    public function output(string $diskPath): string
    {
        $path = $this->outputDirectory().DIRECTORY_SEPARATOR.self::localPath($diskPath);

        $this->ensureDirectory(dirname($path));

        return $path;
    }

    /**
     * The target disk path of a local file written in the output directory,
     * or null when the file is outside of it.
     */
    public function diskPath(string $localPath): ?string
    {
        // On Windows Blender may report paths with forward slashes.
        if (DIRECTORY_SEPARATOR === '\\') {
            $localPath = str_replace('/', '\\', $localPath);
        }

        $prefix = $this->outputDirectory().DIRECTORY_SEPARATOR;

        return str_starts_with($localPath, $prefix)
            ? str_replace(DIRECTORY_SEPARATOR, '/', substr($localPath, strlen($prefix)))
            : null;
    }

    /**
     * Download a file, or every file of a directory, from the disk,
     * streaming it to the input directory.
     *
     * @return array<int, string> The local paths of the downloaded files.
     */
    public function download(Filesystem $disk, string $path, string $diskName = 'source'): array
    {
        $path = self::normalize($path);

        if ($this->isDirectory($disk, $path)) {
            return array_values(array_map(
                fn (string $file): string => $this->downloadFile($disk, $file, $diskName),
                $disk->allFiles($path),
            ));
        }

        return [$this->downloadFile($disk, $path, $diskName)];
    }

    /**
     * Upload every file written in the output directory to the disk,
     * streaming it and keeping the relative structure.
     *
     * @return array<int, string> The disk paths of the uploaded files.
     */
    public function upload(Filesystem $disk): array
    {
        $uploaded = [];

        foreach ($this->outputs() as $localPath) {
            $diskPath = (string) $this->diskPath($localPath);
            $stream = fopen($localPath, 'rb');

            if ($stream === false) {
                throw new BlenderException(sprintf('Unable to read the file [%s].', $localPath));
            }

            try {
                if ($disk->writeStream($diskPath, $stream) === false) {
                    throw new BlenderException(sprintf('Unable to write the file [%s] to the disk.', $diskPath));
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $uploaded[] = $diskPath;
        }

        return $uploaded;
    }

    /**
     * Local paths of the files written in the output directory.
     *
     * @return array<int, string>
     */
    public function outputs(): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->outputDirectory(), FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Delete the temporary directory and all of its content.
     */
    public function delete(): void
    {
        $this->directory->delete();
    }

    /**
     * A normalized disk path, using the directory separator of the local filesystem.
     */
    private static function localPath(string $diskPath): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, self::normalize($diskPath));
    }

    /**
     * Normalize a disk path, refusing paths that would escape the workspace.
     */
    public static function normalize(string $path): string
    {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidArgumentException(sprintf('The disk path [%s] must not contain ".." segments.', $path));
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            throw new InvalidArgumentException(sprintf('The disk path [%s] is not valid.', $path));
        }

        return implode('/', $segments);
    }

    private function downloadFile(Filesystem $disk, string $path, string $diskName): string
    {
        if (! $this->fileExists($disk, $path)) {
            throw FileNotFoundOnDisk::forPath($path, $diskName);
        }

        $source = $disk->readStream($path);

        if (! is_resource($source)) {
            throw FileNotFoundOnDisk::unreadable($path, $diskName);
        }

        $localPath = $this->input($path);

        try {
            $this->ensureDirectory(dirname($localPath));

            $target = fopen($localPath, 'wb');

            if ($target === false) {
                throw new BlenderException(sprintf('Unable to write the file [%s].', $localPath));
            }

            try {
                if (stream_copy_to_stream($source, $target) === false) {
                    throw FileNotFoundOnDisk::unreadable($path, $diskName);
                }
            } finally {
                fclose($target);
            }
        } finally {
            fclose($source);
        }

        return $localPath;
    }

    private function isDirectory(Filesystem $disk, string $path): bool
    {
        return method_exists($disk, 'directoryExists') && $disk->directoryExists($path);
    }

    private function fileExists(Filesystem $disk, string $path): bool
    {
        return method_exists($disk, 'fileExists') ? (bool) $disk->fileExists($path) : $disk->exists($path);
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            throw new BlenderException(sprintf('Unable to create the directory [%s].', $directory));
        }
    }
}
