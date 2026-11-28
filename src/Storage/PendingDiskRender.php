<?php

declare(strict_types=1);

namespace Maize\Blender\Storage;

use BadMethodCallException;
use Illuminate\Support\Traits\Conditionable;
use Maize\Blender\PendingBlender;

/**
 * A render of a file stored on a disk. Every method of PendingBlender
 * is available; `output()` takes a path of the target disk.
 *
 * @mixin PendingBlender
 */
class PendingDiskRender
{
    use Conditionable;

    protected ?string $output = null;

    public function __construct(
        protected readonly DiskBlender $disks,
        protected readonly PendingBlender $pending,
        protected readonly string $file,
    ) {}

    /**
     * Path of the rendered images on the target disk. Use `#` as frame number
     * placeholder (e.g. `renders/frame_####`). Defaults to
     * `{directory of the file}/{file name}_####`.
     */
    public function output(string $path): static
    {
        $this->output = $path;

        return $this;
    }

    /**
     * Download the file, render it and upload the saved images to the target disk.
     *
     * @param  (callable(string, string): mixed)|null  $output
     */
    public function run(?callable $output = null): DiskResult
    {
        return $this->disks->process($this->file, function (Workspace $workspace) use ($output): DiskResult {
            $result = $this->pending
                ->open($workspace->input($this->file))
                ->output($workspace->output($this->outputPattern()))
                ->run($output);

            $savedFiles = array_values(array_filter(array_map(
                $workspace->diskPath(...),
                $result->savedFiles(),
            )));

            return new DiskResult($result, $this->disks->targetDisk(), $savedFiles);
        });
    }

    /**
     * @param  (callable(string, string): mixed)|null  $output
     */
    public function runOrFail(?callable $output = null): DiskResult
    {
        return $this->run($output)->throw();
    }

    public function start(): never
    {
        throw new BadMethodCallException('Renders of files stored on a disk can not be started asynchronously: use run() in a queued job.');
    }

    public function pendingBlender(): PendingBlender
    {
        return $this->pending;
    }

    protected function outputPattern(): string
    {
        if ($this->output !== null) {
            return $this->output;
        }

        $directory = pathinfo(Workspace::normalize($this->file), PATHINFO_DIRNAME);
        $name = pathinfo($this->file, PATHINFO_FILENAME).'_####';

        return $directory === '.' ? $name : $directory.'/'.$name;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if ($method === 'open') {
            throw new BadMethodCallException(sprintf('Method %s::%s() is not available for renders of files stored on a disk.', static::class, $method));
        }

        $result = $this->pending->{$method}(...$parameters);

        return $result === $this->pending ? $this : $result;
    }
}
