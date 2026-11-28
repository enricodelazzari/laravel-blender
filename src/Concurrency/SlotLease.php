<?php

declare(strict_types=1);

namespace Maize\Blender\Concurrency;

use Illuminate\Contracts\Cache\Lock;

/**
 * The cache locks held by a Blender process: one slot, or every slot
 * (and the exclusive gate) for an exclusive process.
 *
 * Every lock has its own random owner token, so releasing a lease never
 * frees a slot that expired and was acquired by another process meanwhile.
 *
 * @internal
 */
final class SlotLease
{
    private bool $released = false;

    /**
     * @param  array<int, Lock>  $locks
     */
    public function __construct(private readonly array $locks) {}

    /**
     * Release the held locks (in reverse order). Calling it again does nothing.
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;

        foreach (array_reverse($this->locks) as $lock) {
            $lock->release();
        }
    }

    public function released(): bool
    {
        return $this->released;
    }
}
