<?php

declare(strict_types=1);

namespace Maize\Blender\Support;

use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Maize\Blender\BlenderResult;

/**
 * A Blender process started asynchronously: once it exited, `wait()` (and `waitUntil()`)
 * report the last progress and fire the `BlenderFinished` or `BlenderFailed` event.
 * Every other method is forwarded to the underlying process.
 *
 * @mixin \Illuminate\Process\InvokedProcess
 */
final class ObservedProcess implements InvokedProcess
{
    public function __construct(
        private readonly InvokedProcess $process,
        private readonly InvocationObserver $observer,
    ) {}

    /**
     * The underlying Laravel process.
     */
    public function process(): InvokedProcess
    {
        return $this->process;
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
        return $this->process->running();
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

    /**
     * Wait for the process to finish. Like Laravel, a given output callback replaces the one given to `start()`
     * (the progress callbacks keep being called).
     *
     * @return ProcessResult
     */
    #[\Override]
    public function wait(?callable $output = null)
    {
        return $this->observe(fn (): ProcessResult => $this->process->wait($output === null ? null : $this->observer->output($output)));
    }

    /**
     * @return ProcessResult
     */
    #[\Override]
    public function waitUntil(?callable $output = null)
    {
        return $this->observe(fn (): ProcessResult => $this->process->waitUntil($output === null ? null : $this->observer->output($output)), false);
    }

    /**
     * @param  Closure(): ProcessResult  $wait
     */
    private function observe(Closure $wait, bool $exited = true): ProcessResult
    {
        try {
            $result = $wait();
        } catch (ProcessTimedOutException $e) {
            $this->observer->finished(new BlenderResult($e->result), $e);

            throw $e;
        }

        if ($exited || ! $this->process->running()) {
            $this->observer->finished(new BlenderResult($result));
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->process->{$method}(...$parameters);
    }
}
