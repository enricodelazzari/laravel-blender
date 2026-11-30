<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

/**
 * Types of the lights added with `addLight()`.
 */
enum LightType: string
{
    /**
     * Parallel light from a direction, like the sun: its energy is in W/m² (3 by default).
     */
    case Sun = 'SUN';

    /**
     * Omnidirectional light from a point: its energy is in watts (1000 by default), as for the other types.
     */
    case Point = 'POINT';

    case Spot = 'SPOT';

    case Area = 'AREA';
}
