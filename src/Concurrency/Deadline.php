<?php

declare(strict_types=1);

namespace Maize\Blender\Concurrency;

use Illuminate\Support\Carbon;

/**
 * The end of the time spent waiting for a slot.
 *
 * Time is measured with Carbon (so `Carbon::setTestNow()` and
 * `Sleep::fake(syncWithCarbon: true)` move it) and by adding up the time
 * slept: the wait ends as soon as one of them says so, which keeps it
 * bounded even when `Sleep::fake()` is used without syncing with Carbon.
 *
 * @internal
 */
final class Deadline
{
    private readonly Carbon $endsAt;

    private int $slept = 0;

    public function __construct(private readonly int $seconds)
    {
        $this->endsAt = Carbon::now()->addSeconds($seconds);
    }

    public function remainingMilliseconds(): int
    {
        return max(0, min(
            (int) floor(Carbon::now()->diffInMilliseconds($this->endsAt, false)),
            $this->seconds * 1000 - $this->slept,
        ));
    }

    public function slept(int $milliseconds): void
    {
        $this->slept += $milliseconds;
    }
}
