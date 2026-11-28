<?php

declare(strict_types=1);

namespace Maize\Blender\Exceptions;

final class FileNotFoundOnDisk extends BlenderException
{
    public static function forPath(string $path, string $disk): self
    {
        return new self(sprintf('The file [%s] does not exist on the [%s] disk.', $path, $disk));
    }

    public static function unreadable(string $path, string $disk): self
    {
        return new self(sprintf('Unable to read the file [%s] from the [%s] disk.', $path, $disk));
    }
}
