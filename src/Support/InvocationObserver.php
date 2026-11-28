<?php

declare(strict_types=1);

namespace Maize\Blender\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Facade;
use Maize\Blender\BlenderResult;
use Maize\Blender\Events\BlenderFailed;
use Maize\Blender\Events\BlenderFinished;
use Maize\Blender\Events\BlenderStarted;
use Maize\Blender\PendingBlender;
use Maize\Blender\Progress\ProgressParser;
use Maize\Blender\Progress\RenderProgress;
use Throwable;

/**
 * Observes a single Blender invocation: parses the render progress from the output
 * (calling the user's output callback too) and fires the Blender events.
 *
 * @internal
 */
final class InvocationObserver
{
    private ?ProgressParser $parser = null;

    private ?CarbonImmutable $startedAt = null;

    private float $startedTime = 0.0;

    private bool $done = false;

    /** @var (Closure(string, string): mixed)|null */
    private readonly ?Closure $userOutput;

    /**
     * @param  (callable(string, string): mixed)|null  $output  The user's output callback.
     * @param  array<int, Closure(RenderProgress): mixed>  $progressCallbacks
     * @param  array<int, Closure(string, RenderProgress): mixed>  $frameSavedCallbacks
     */
    public function __construct(
        private readonly PendingBlender $pending,
        ?callable $output = null,
        private readonly array $progressCallbacks = [],
        private readonly array $frameSavedCallbacks = [],
        private readonly ?int $totalFrames = null,
    ) {
        $this->userOutput = $output === null ? null : $output(...);
    }

    /**
     * Run a process synchronously: the callback receives the output callback to pass to the process.
     *
     * @param  Closure((callable(string, string): mixed)|null): BlenderResult  $run
     */
    public function run(Closure $run): BlenderResult
    {
        $this->started(false);

        try {
            $result = $run($this->output($this->userOutput));
        } catch (ProcessTimedOutException $e) {
            $this->finished(new BlenderResult($e->result), $e);

            throw $e;
        }

        return $this->finished($result);
    }

    /**
     * Start a process asynchronously: `wait()` on the returned process fires the finished/failed events.
     *
     * @param  Closure((callable(string, string): mixed)|null): InvokedProcess  $start
     */
    public function start(Closure $start): InvokedProcess
    {
        $this->started(true);

        return new ObservedProcess($start($this->output($this->userOutput)), $this);
    }

    /**
     * The output callback to give to the process: the progress parser and the given callback.
     *
     * @param  (callable(string, string): mixed)|null  $output
     * @return (callable(string, string): mixed)|null
     */
    public function output(?callable $output): ?callable
    {
        if ($this->progressCallbacks === [] && $this->frameSavedCallbacks === []) {
            return $output;
        }

        $parser = $this->parser ??= new ProgressParser($this->totalFrames);

        return function (string $type, string $buffer) use ($output, $parser): mixed {
            $result = $output === null ? null : $output($type, $buffer);

            $this->report($parser->feed($type, $buffer));

            // waitUntil() stops when the callback returns true.
            return $result;
        };
    }

    /**
     * Report the last partial lines and fire the finished or failed event (only once).
     */
    public function finished(BlenderResult $result, ?Throwable $exception = null): BlenderResult
    {
        if ($this->done) {
            return $result;
        }

        $this->done = true;

        $this->report($this->parser?->flush() ?? []);

        $duration = round(hrtime(true) / 1e9 - $this->startedTime, 6);
        $startedAt = $this->startedAt ?? CarbonImmutable::now();

        $this->dispatch($result->successful() && $exception === null
            ? new BlenderFinished($this->pending, $result, $duration, $result->savedFiles(), $startedAt)
            : new BlenderFailed($this->pending, $result, $duration, $startedAt, $exception));

        return $result;
    }

    private function started(bool $async): void
    {
        $this->startedAt = CarbonImmutable::now();
        $this->startedTime = hrtime(true) / 1e9;

        $this->dispatch(new BlenderStarted($this->pending, $this->pending->toArray(), $this->startedAt, $async));
    }

    /**
     * @param  array<int, RenderProgress>  $reported
     */
    private function report(array $reported): void
    {
        foreach ($reported as $progress) {
            foreach ($this->progressCallbacks as $callback) {
                $callback($progress);
            }

            if ($progress->savedFile !== null) {
                foreach ($this->frameSavedCallbacks as $callback) {
                    $callback($progress->savedFile, $progress);
                }
            }
        }
    }

    private function dispatch(object $event): void
    {
        $app = Facade::getFacadeApplication();

        if ($app === null || ! $app->bound(Dispatcher::class)) {
            return;
        }

        $app->make(Dispatcher::class)->dispatch($event);
    }
}
