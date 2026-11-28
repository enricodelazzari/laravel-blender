<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

enum Engine: string
{
    case Cycles = 'CYCLES';

    /**
     * EEVEE, for every Blender version. Its identifier is `BLENDER_EEVEE` before
     * Blender 4.2 and since Blender 5.0, `BLENDER_EEVEE_NEXT` from 4.2 up to 4.5:
     * the one of the binary in use is picked when the command is built.
     */
    case Eevee = 'BLENDER_EEVEE';

    /**
     * EEVEE as named by Blender 4.2 up to 4.5. It is the same engine as {@see Engine::Eevee}
     * and it is mapped to the identifier of the binary in use as well.
     *
     * @deprecated Use {@see Engine::Eevee}, which works with every Blender version.
     */
    case EeveeNext = 'BLENDER_EEVEE_NEXT';

    case Workbench = 'BLENDER_WORKBENCH';

    /**
     * Whether the given engine is EEVEE, under any of its names.
     */
    public static function isEevee(self|string $engine): bool
    {
        $identifier = $engine instanceof self ? $engine->value : $engine;

        // String identifiers on purpose: the EeveeNext case is deprecated and must not be referenced.
        return in_array($identifier, ['BLENDER_EEVEE', 'BLENDER_EEVEE_NEXT'], true);
    }

    /**
     * The identifier of the given engine accepted by the given Blender version (e.g. "4.2.3"):
     * EEVEE is mapped to the name used by that version, any other engine is returned as is.
     */
    public static function identifierFor(self|string $engine, string $version): string
    {
        $identifier = $engine instanceof self ? $engine->value : $engine;

        if (! self::isEevee($identifier)) {
            return $identifier;
        }

        return version_compare($version, '4.2', '>=') && version_compare($version, '5.0', '<')
            ? 'BLENDER_EEVEE_NEXT'
            : 'BLENDER_EEVEE';
    }
}
