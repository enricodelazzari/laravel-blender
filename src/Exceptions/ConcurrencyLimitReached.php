<?php

declare(strict_types=1);

namespace Maize\Blender\Exceptions;

/**
 * No Blender process slot became available within the configured waiting time.
 */
final class ConcurrencyLimitReached extends BlenderException
{
    public static function afterWaiting(int $limit, int $seconds, bool $exclusive = false): self
    {
        return new self(sprintf(
            $exclusive
                ? 'Unable to run an exclusive Blender process: the other Blender processes (limit: %d) did not finish within %d seconds.'
                : 'Unable to start a Blender process: all the %d slots were still in use after waiting %d seconds.',
            $limit,
            $seconds,
        ));
    }
}
