<?php

declare(strict_types=1);

namespace Maize\Blender\Exceptions;

final class InvalidConfiguration extends BlenderException
{
    public static function forKey(string $key, string $expected, mixed $value): self
    {
        return new self(sprintf(
            'The Blender option [%s] must be %s, %s given.',
            $key,
            $expected,
            get_debug_type($value),
        ));
    }

    public static function invalidValue(string $key, string $expected, mixed $value): self
    {
        return new self(sprintf(
            'The Blender option [%s] must be %s, [%s] given.',
            $key,
            $expected,
            is_scalar($value) ? var_export($value, true) : get_debug_type($value),
        ));
    }
}
