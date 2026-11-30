<?php

declare(strict_types=1);

namespace Maize\Blender\Testing;

use Illuminate\Contracts\Process\InvokedProcess;
use Maize\Blender\BlenderResult;
use Maize\Blender\PendingBlender;

/**
 * A pending Blender invocation that never spawns a process: it is
 * recorded and answered by the {@see BlenderFake} it belongs to.
 *
 * It never takes a concurrency slot either, so no lock store is needed:
 * the settings (`exclusive()`, `concurrencyLimit()`, ...) are only recorded,
 * see `concurrency()`.
 */
final class FakePendingBlender extends PendingBlender
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, private readonly BlenderFake $fake)
    {
        parent::__construct($config);
    }

    #[\Override]
    public function run(?callable $output = null): BlenderResult
    {
        return $this->observer($output)->run(
            fn (?callable $output): BlenderResult => $this->fake->handle($this, $output),
        );
    }

    #[\Override]
    public function start(?callable $output = null): InvokedProcess
    {
        return $this->observer($output)->start(
            fn (?callable $output): InvokedProcess => $this->fake->handleAsync($this, $output),
        );
    }

    /**
     * The version given to `usingVersion()`, or the fake version (see {@see BlenderFake::fakeVersion()}).
     */
    #[\Override]
    public function blenderVersion(): string
    {
        return $this->blenderVersion === null ? $this->fake->version() : parent::blenderVersion();
    }

    /**
     * The main file this invocation opens, if any.
     */
    public function file(): ?string
    {
        return $this->file;
    }

    /**
     * The exact path of the still image this invocation renders, if any.
     */
    public function stillPath(): ?string
    {
        return $this->still;
    }

    /**
     * The exact paths of the views this invocation renders (`renderViews()`, `thumbnails()`).
     *
     * @return array<int, string>
     */
    public function viewPaths(): array
    {
        return array_column($this->views ?? [], 'path');
    }

    /**
     * The exact path of the video this invocation renders, if any.
     */
    public function videoPath(): ?string
    {
        return $this->video['path'] ?? null;
    }
}
