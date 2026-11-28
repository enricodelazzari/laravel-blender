<?php

declare(strict_types=1);

namespace Maize\Blender\Events;

use Carbon\CarbonImmutable;
use Maize\Blender\PendingBlender;

/**
 * Fired right before a Blender process is started, by `run()` and `start()`.
 */
final readonly class BlenderStarted
{
    /**
     * @param  array<int, string>  $command
     */
    public function __construct(
        public PendingBlender $blender,
        public array $command,
        public CarbonImmutable $startedAt,
        public bool $async = false,
    ) {}
}
