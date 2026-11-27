<?php

declare(strict_types=1);

namespace Maize\Blender\Exceptions;

final class InvalidArgument extends BlenderException
{
    /**
     * Ensure the value can be safely passed on the command line.
     *
     * NUL bytes cannot be part of a process argument: the operating system
     * would silently truncate the value (or the process would fail to start).
     */
    public static function assertNoNullBytes(string $value, string $label = 'argument'): void
    {
        if (str_contains($value, "\0")) {
            throw new self(sprintf(
                'The Blender %s [%s] contains a NUL byte.',
                $label,
                str_replace("\0", '\0', $value),
            ));
        }
    }
}
