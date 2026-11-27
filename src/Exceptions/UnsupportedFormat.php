<?php

namespace Maize\Blender\Exceptions;

class UnsupportedFormat extends BlenderException
{
    /**
     * @param  array<int, string>  $supported
     */
    public static function forExtension(string $extension, array $supported): self
    {
        return new self(sprintf(
            'The file extension [%s] is not supported. Supported extensions: %s.',
            $extension === '' ? '(none)' : $extension,
            implode(', ', $supported),
        ));
    }
}
