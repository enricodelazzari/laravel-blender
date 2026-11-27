<?php

declare(strict_types=1);

namespace Maize\Blender\Enums;

/**
 * Render output formats accepted by Blender's `-F` / `--render-format` option.
 */
enum OutputFormat: string
{
    case Png = 'PNG';
    case Jpeg = 'JPEG';
    case Bmp = 'BMP';
    case Tga = 'TGA';
    case TgaRaw = 'RAWTGA';
    case Iris = 'IRIS';
    case Jpeg2000 = 'JP2';
    case Cineon = 'CINEON';
    case Dpx = 'DPX';
    case OpenExr = 'OPEN_EXR';
    case OpenExrMultilayer = 'OPEN_EXR_MULTILAYER';
    case Hdr = 'HDR';
    case Tiff = 'TIFF';
    case WebP = 'WEBP';
}
