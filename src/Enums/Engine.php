<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

enum Engine: string
{
    case Cycles = 'CYCLES';

    /**
     * EEVEE identifier for Blender < 4.2 and >= 5.0 (Blender 5.0 renamed BLENDER_EEVEE_NEXT back to BLENDER_EEVEE).
     */
    case Eevee = 'BLENDER_EEVEE';

    /**
     * EEVEE identifier for Blender 4.2 up to 4.5 only; it is not accepted by Blender 5.0 and later.
     */
    case EeveeNext = 'BLENDER_EEVEE_NEXT';

    case Workbench = 'BLENDER_WORKBENCH';
}
