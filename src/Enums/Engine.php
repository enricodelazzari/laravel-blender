<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

enum Engine: string
{
    case Cycles = 'CYCLES';

    /**
     * EEVEE identifier for Blender < 4.2.
     */
    case Eevee = 'BLENDER_EEVEE';

    /**
     * EEVEE identifier for Blender >= 4.2.
     */
    case EeveeNext = 'BLENDER_EEVEE_NEXT';

    case Workbench = 'BLENDER_WORKBENCH';
}
