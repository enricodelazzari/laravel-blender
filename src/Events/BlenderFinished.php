<?php

declare(strict_types=1);

namespace Maize\Blender\Events;

use Carbon\CarbonImmutable;
use Maize\Blender\BlenderResult;
use Maize\Blender\PendingBlender;

/**
 * Fired when a Blender process completed successfully: by `run()`, or by
 * `wait()` on the process returned by `start()`.
 */
final readonly class BlenderFinished
{
    /**
     * @param  float  $duration  In seconds.
     * @param  array<int, string>  $savedFiles  The files written by Blender, see {@see BlenderResult::savedFiles()}.
     */
    public function __construct(
        public PendingBlender $blender,
        public BlenderResult $result,
        public float $duration,
        public array $savedFiles,
        public CarbonImmutable $startedAt,
    ) {}
}
