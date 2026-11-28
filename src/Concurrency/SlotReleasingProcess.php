<?php

declare(strict_types=1);

namespace Maize\Blender\Concurrency;

use Illuminate\Contracts\Process\InvokedProcess;

/**
 * A Blender process started asynchronously that holds a concurrency slot:
 * the slot is released when `wait()` returns (or throws), as soon as
 * `running()` reports that the process ended, when it is stopped, and when
 * this object is destroyed (the underlying process is then stopped too).
 *
 * When none of these happen, for example because the PHP process dies,
 * the slot is freed by the lock TTL.
 */
final class SlotReleasingProcess implements InvokedProcess
{
    public function __construct(
        private readonly InvokedProcess $process,
        private readonly SlotLease $lease,
    ) {}

    /**
     * The decorated process.
     */
    public function process(): InvokedProcess
    {
        return $this->process;
    }

    /**
     * Release the slot now, even if the process is still running.
     */
    public function releaseSlot(): void
    {
        $this->lease->release();
    }

    public function slotReleased(): bool
    {
        return $this->lease->released();
    }

    #[\Override]
    public function id()
    {
        return $this->process->id();
    }

    #[\Override]
    public function command()
    {
        return $this->process->command();
    }

    #[\Override]
    public function signal(int $signal)
    {
        $this->process->signal($signal);

        return $this;
    }

    #[\Override]
    public function running()
    {
        $running = $this->process->running();

        if (! $running) {
            $this->lease->release();
        }

        return $running;
    }

    #[\Override]
    public function output()
    {
        return $this->process->output();
    }

    #[\Override]
    public function errorOutput()
    {
        return $this->process->errorOutput();
    }

    #[\Override]
    public function latestOutput()
    {
        return $this->process->latestOutput();
    }

    #[\Override]
    public function latestErrorOutput()
    {
        return $this->process->latestErrorOutput();
    }

    #[\Override]
    public function wait(?callable $output = null)
    {
        try {
            return $this->process->wait($output);
        } finally {
            $this->lease->release();
        }
    }

    #[\Override]
    public function waitUntil(?callable $output = null)
    {
        try {
            return $this->process->waitUntil($output);
        } finally {
            $this->running();
        }
    }

    /**
     * Stop the process (when the decorated process supports it) and release the slot.
     */
    public function stop(float $timeout = 10, ?int $signal = null): static
    {
        try {
            if (method_exists($this->process, 'stop')) {
                $this->process->stop($timeout, $signal);
            }
        } finally {
            $this->lease->release();
        }

        return $this;
    }

    /**
     * Forward other methods of the decorated process (e.g. `ensureNotTimedOut()`).
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->process->{$method}(...$arguments);
    }

    public function __destruct()
    {
        $this->lease->release();
    }
}
