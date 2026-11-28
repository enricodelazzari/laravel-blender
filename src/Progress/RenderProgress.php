<?php

declare(strict_types=1);

namespace Maize\Blender\Progress;

/**
 * A snapshot of the progress of a render, parsed from Blender's output.
 */
final readonly class RenderProgress
{
    /**
     * @param  int|null  $frame  The frame being rendered (null when no frame was reported yet).
     * @param  int|null  $totalFrames  The number of frames to render, when known from `frame()`, `animation($start, $end)` or `renderStill()`.
     * @param  int  $framesCompleted  The number of frames already rendered.
     * @param  float  $percent  Overall progress (0-100) when the total number of frames is known, progress of the current frame otherwise.
     * @param  string  $line  The output line this snapshot was parsed from.
     * @param  string|null  $savedFile  The file saved by Blender, when the line is a `Saved: '...'` message.
     */
    public function __construct(
        public ?int $frame,
        public ?int $totalFrames,
        public int $framesCompleted,
        public ?int $samplesDone,
        public ?int $samplesTotal,
        public ?int $tilesDone,
        public ?int $tilesTotal,
        public float $percent,
        public string $line,
        public ?string $savedFile = null,
    ) {}

    /**
     * Whether this snapshot reports a saved file.
     */
    public function frameSaved(): bool
    {
        return $this->savedFile !== null;
    }
}
