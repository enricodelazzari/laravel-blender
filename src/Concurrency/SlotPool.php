<?php

declare(strict_types=1);

namespace Maize\Blender\Concurrency;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Sleep;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;

/**
 * A fixed number of process slots, each one an atomic cache lock
 * (`laravel-blender:slot:0` ... `laravel-blender:slot:{limit - 1}`).
 *
 * A normal process holds any one free slot. An exclusive process first takes
 * the `laravel-blender:exclusive` gate, which stops normal processes from
 * taking new slots, then waits for every slot, in ascending order, so it
 * never runs alongside another Blender process. Taking the gate first means
 * that a steady flow of normal processes can not starve an exclusive one,
 * and that two exclusive processes never hold part of the slots each.
 *
 * @internal
 */
final class SlotPool
{
    public const string SLOT_LOCK = 'laravel-blender:slot:';

    public const string EXCLUSIVE_LOCK = 'laravel-blender:exclusive';

    /**
     * Milliseconds between two attempts to get a free slot.
     */
    public const int POLL_INTERVAL = 250;

    /**
     * Seconds the gate is held while a normal process checks it,
     * in case the PHP process dies right after taking it.
     */
    private const int GATE_CHECK_TTL = 5;

    public function __construct(
        private readonly LockProvider $locks,
        private readonly int $limit,
        private readonly int $wait,
        private readonly int $ttl,
    ) {}

    /**
     * Acquire a slot (or every slot), waiting up to `wait` seconds.
     *
     * @throws ConcurrencyLimitReached When no slot became available in time.
     */
    public function acquire(bool $exclusive = false): SlotLease
    {
        $deadline = new Deadline($this->wait);

        return $exclusive ? $this->acquireAll($deadline) : new SlotLease([$this->acquireOne($deadline)]);
    }

    private function acquireOne(Deadline $deadline): Lock
    {
        return $this->await($deadline, false, function (): ?Lock {
            if (! $this->gateIsFree()) {
                return null;
            }

            for ($slot = 0; $slot < $this->limit; $slot++) {
                $lock = $this->locks->lock(self::SLOT_LOCK.$slot, $this->ttl);

                if ($lock->get() === true) {
                    return $lock;
                }
            }

            return null;
        });
    }

    private function acquireAll(Deadline $deadline): SlotLease
    {
        /** @var array<int, Lock> $held */
        $held = [];

        try {
            $held[] = $this->await($deadline, true, fn (): ?Lock => $this->attempt(self::EXCLUSIVE_LOCK));

            for ($slot = 0; $slot < $this->limit; $slot++) {
                $held[] = $this->await($deadline, true, fn (): ?Lock => $this->attempt(self::SLOT_LOCK.$slot));
            }
        } catch (ConcurrencyLimitReached $exception) {
            (new SlotLease($held))->release();

            throw $exception;
        }

        return new SlotLease($held);
    }

    private function attempt(string $name): ?Lock
    {
        $lock = $this->locks->lock($name, $this->ttl);

        return $lock->get() === true ? $lock : null;
    }

    /**
     * Whether no exclusive process holds (or is waiting for) the slots.
     * Locks can not be inspected, so the gate is taken and released at once.
     */
    private function gateIsFree(): bool
    {
        $gate = $this->locks->lock(self::EXCLUSIVE_LOCK, self::GATE_CHECK_TTL);

        if ($gate->get() !== true) {
            return false;
        }

        $gate->release();

        return true;
    }

    /**
     * Call the attempt until it returns a lock, sleeping between two attempts.
     *
     * @param  Closure(): ?Lock  $attempt
     *
     * @throws ConcurrencyLimitReached
     */
    private function await(Deadline $deadline, bool $exclusive, Closure $attempt): Lock
    {
        while (true) {
            if (($lock = $attempt()) !== null) {
                return $lock;
            }

            $milliseconds = min(self::POLL_INTERVAL, $deadline->remainingMilliseconds());

            if ($milliseconds <= 0) {
                throw ConcurrencyLimitReached::afterWaiting($this->limit, $this->wait, $exclusive);
            }

            Sleep::for($milliseconds)->milliseconds();

            $deadline->slept($milliseconds);
        }
    }
}
