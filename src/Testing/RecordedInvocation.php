<?php

declare(strict_types=1);

namespace Maize\Blender\Testing;

use Illuminate\Support\Str;
use Maize\Blender\PendingBlender;

/**
 * A Blender invocation recorded by {@see BlenderFake}.
 */
final readonly class RecordedInvocation
{
    public function __construct(
        private PendingBlender $pending,
        private bool $async = false,
    ) {}

    public function pending(): PendingBlender
    {
        return $this->pending;
    }

    /**
     * The full command line, as an array of arguments.
     *
     * @return array<int, string>
     */
    public function command(): array
    {
        return $this->pending->toArray();
    }

    public function commandLine(): string
    {
        return $this->pending->toCommand();
    }

    /**
     * Whether the invocation was started asynchronously (`start()`).
     */
    public function async(): bool
    {
        return $this->async;
    }

    /**
     * The main file opened by Blender.
     */
    public function file(): ?string
    {
        return $this->pending instanceof FakePendingBlender ? $this->pending->file() : null;
    }

    /**
     * The Python script files run by the invocation.
     *
     * @return array<int, string>
     */
    public function scripts(): array
    {
        return $this->optionValues('--python');
    }

    /**
     * The Python expressions run by the invocation.
     *
     * @return array<int, string>
     */
    public function expressions(): array
    {
        return $this->optionValues('--python-expr');
    }

    /**
     * The frames requested with `--render-frame`.
     *
     * @return array<int, string>
     */
    public function frames(): array
    {
        $value = $this->optionValues('--render-frame')[0] ?? null;

        return $value === null ? [] : explode(',', $value);
    }

    public function rendersAnimation(): bool
    {
        return in_array('--render-anim', $this->beforeSeparator(), true);
    }

    /**
     * Whether the invocation renders a video (`renderVideo()`).
     */
    public function rendersVideo(): bool
    {
        return $this->videoPath() !== null;
    }

    public function renders(): bool
    {
        return $this->rendersAnimation() || $this->rendersVideo() || $this->optionValues('--render-frame') !== [];
    }

    /**
     * The arguments passed to Python scripts (after `--`).
     *
     * @return array<int, string>
     */
    public function arguments(): array
    {
        $command = $this->command();
        $position = array_search('--', $command, true);

        return $position === false ? [] : array_slice($command, $position + 1);
    }

    /**
     * The value of the given script argument, in both the `--output value`
     * and the `--output=value` forms.
     */
    public function argument(string $name): ?string
    {
        $arguments = $this->arguments();

        foreach ($arguments as $position => $argument) {
            if (str_starts_with($argument, $name.'=')) {
                return substr($argument, strlen($name) + 1);
            }

            if ($argument === $name) {
                return $arguments[$position + 1] ?? null;
            }
        }

        return null;
    }

    /**
     * The render output path (`--render-output`).
     */
    public function output(): ?string
    {
        return $this->optionValues('--render-output')[0] ?? null;
    }

    public function ranScript(string $script): bool
    {
        return array_any(
            $this->scripts(),
            fn (string $path): bool => $path === $script || basename($path) === $script,
        );
    }

    public function isConversion(): bool
    {
        return $this->ranScript('convert.py');
    }

    public function isInspection(): bool
    {
        return $this->ranScript('inspect.py');
    }

    public function isThumbnail(): bool
    {
        return $this->ranScript('thumbnail.py');
    }

    /**
     * The exact output path of `renderStill()` (and thumbnails), if any.
     */
    public function stillPath(): ?string
    {
        return $this->pending instanceof FakePendingBlender ? $this->pending->stillPath() : null;
    }

    /**
     * The conversions of `conversions()` and `convertMany()` (`[input => output]`), if any.
     *
     * @return array<string, string>
     */
    public function conversions(): array
    {
        $batch = json_decode($this->argument('--batch') ?? '[]', true);
        $conversions = [];

        foreach (is_array($batch) ? $batch : [] as $conversion) {
            $input = is_array($conversion) ? ($conversion['input'] ?? null) : null;
            $output = is_array($conversion) ? ($conversion['output'] ?? null) : null;

            if (is_string($input) && is_string($output)) {
                $conversions[$input] = $output;
            }
        }

        return $conversions;
    }

    /**
     * The exact output paths of `renderViews()` (and `thumbnails()`), if any.
     *
     * @return array<int, string>
     */
    public function viewPaths(): array
    {
        return $this->pending instanceof FakePendingBlender ? $this->pending->viewPaths() : [];
    }

    /**
     * The exact output path of `renderVideo()`, if any.
     */
    public function videoPath(): ?string
    {
        return $this->pending instanceof FakePendingBlender ? $this->pending->videoPath() : null;
    }

    /**
     * The file read by a conversion or inspection: the opened file for
     * .blend files, the `--input` argument otherwise.
     */
    public function input(): ?string
    {
        return $this->file() ?? $this->argument('--input');
    }

    /**
     * Whether the pattern matches the opened file, a script (path or
     * file name) or the command line. `*` wildcards are supported.
     */
    public function matches(string $pattern): bool
    {
        $candidates = [$this->input(), ...$this->scripts(), ...array_map(basename(...), $this->scripts()), $this->commandLine()];

        return array_any(
            array_filter($candidates, is_string(...)),
            fn (string $candidate): bool => $pattern === $candidate || Str::is($pattern, $candidate),
        );
    }

    /**
     * @return array<int, string>
     */
    private function beforeSeparator(): array
    {
        $command = $this->command();
        $position = array_search('--', $command, true);

        return $position === false ? $command : array_slice($command, 0, $position);
    }

    /**
     * @return array<int, string>
     */
    private function optionValues(string $option): array
    {
        $command = $this->beforeSeparator();
        $values = [];

        foreach ($command as $index => $item) {
            if ($item === $option && isset($command[$index + 1])) {
                $values[] = $command[$index + 1];
            }
        }

        return $values;
    }
}
