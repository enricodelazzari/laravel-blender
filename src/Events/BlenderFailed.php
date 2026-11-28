<?php

declare(strict_types=1);

namespace Maize\Blender\Events;

use Carbon\CarbonImmutable;
use Maize\Blender\BlenderResult;
use Maize\Blender\PendingBlender;
use Throwable;

/**
 * Fired when a Blender process failed (see {@see BlenderResult::failed()}) or timed out:
 * by `run()`, or by `wait()` on the process returned by `start()`.
 */
final readonly class BlenderFailed
{
    /**
     * @param  float  $duration  In seconds.
     * @param  Throwable|null  $exception  The timeout exception, when the process timed out (it is rethrown after the event).
     */
    public function __construct(
        public PendingBlender $blender,
        public BlenderResult $result,
        public float $duration,
        public CarbonImmutable $startedAt,
        public ?Throwable $exception = null,
    ) {}
}
