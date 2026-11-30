<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

/**
 * Video codecs of Blender's FFmpeg output (`render.ffmpeg.codec`).
 * Any other identifier supported by the Blender build can be given as a string.
 */
enum VideoCodec: string
{
    case H264 = 'H264';
    case Mpeg4 = 'MPEG4';
    case Av1 = 'AV1';

    /**
     * VP9, named "WEBM" by Blender.
     */
    case Vp9 = 'WEBM';

    case Theora = 'THEORA';

    /**
     * Lossless, keeps the alpha channel of transparent renders (in .mkv and .avi files).
     */
    case Ffv1 = 'FFV1';

    /**
     * Lossless, keeps the alpha channel of transparent renders.
     */
    case Png = 'PNG';

    /**
     * QuickTime Animation: lossless, keeps the alpha channel of transparent renders (in .mov files).
     */
    case Qtrle = 'QTRLE';

    case Dnxhd = 'DNXHD';
}
