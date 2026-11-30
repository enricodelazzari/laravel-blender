<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

/**
 * Constant rate factor of Blender's FFmpeg output (`render.ffmpeg.constant_rate_factor`),
 * used by the H.264, AV1 and VP9 codecs.
 */
enum VideoQuality: string
{
    case Lossless = 'LOSSLESS';
    case PerceptuallyLossless = 'PERC_LOSSLESS';
    case High = 'HIGH';
    case Medium = 'MEDIUM';
    case Low = 'LOW';
    case VeryLow = 'VERYLOW';
    case Lowest = 'LOWEST';
}
