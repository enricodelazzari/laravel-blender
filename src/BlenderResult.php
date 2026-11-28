<?php

declare(strict_types=1);

namespace Maize\Blender;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Str;
use JsonException;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\BlenderProcessFailed;

final class BlenderResult
{
    /**
     * Marker printed by the bundled Python scripts (and by your own scripts,
     * via `laravel_blender.output()`) to return structured data.
     */
    public const string JSON_MARKER = '@@LARAVEL_BLENDER_JSON@@';

    /**
     * Blender messages that mean the job did not do what was requested,
     * even if the process exited with code 0.
     *
     * @var array<int, string>
     */
    private const array FATAL_MESSAGES = [
        'Error: Cannot read file',
        'Error: File format is not supported',
        'Error: Unable to open',
    ];

    public function __construct(private readonly ProcessResult $result) {}

    public function process(): ProcessResult
    {
        return $this->result;
    }

    public function command(): string
    {
        return $this->result->command();
    }

    public function exitCode(): ?int
    {
        return $this->result->exitCode();
    }

    public function successful(): bool
    {
        return $this->result->successful() && ! $this->hasFatalMessages();
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }

    public function output(): string
    {
        return $this->result->output();
    }

    public function errorOutput(): string
    {
        return $this->result->errorOutput();
    }

    /**
     * Throw an exception if the Blender process failed.
     *
     * @return $this
     *
     * @throws BlenderProcessFailed
     */
    public function throw(?callable $callback = null): static
    {
        if ($this->successful()) {
            return $this;
        }

        $exception = new BlenderProcessFailed($this);

        if ($callback !== null) {
            $callback($this, $exception);
        }

        throw $exception;
    }

    /**
     * Throw an exception if the Blender process failed and the given condition is true.
     *
     * @return $this
     */
    public function throwIf(bool $condition, ?callable $callback = null): static
    {
        return $condition ? $this->throw($callback) : $this;
    }

    /**
     * The files written by Blender, as reported in its output (`Saved: '...'`).
     *
     * Blender 5 logs through its unified logger, which prefixes the message
     * (timestamp, category) and may write it to stderr: both are supported.
     *
     * @return array<int, string>
     */
    public function savedFiles(): array
    {
        preg_match_all("/(?:^|[\s|:])Saved: ['\"](.+?)['\"]/m", $this->combinedOutput(), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Error lines and Python tracebacks reported by Blender.
     *
     * @return array<int, string>
     */
    public function errors(): array
    {
        $errors = [];
        $traceback = null;

        foreach (preg_split('/\R/', $this->combinedOutput()) ?: [] as $line) {
            if ($traceback !== null) {
                $traceback[] = $line;

                if ($line !== '' && ! str_starts_with($line, ' ')) {
                    $errors[] = implode("\n", $traceback);
                    $traceback = null;
                }

                continue;
            }

            if (str_starts_with($line, 'Traceback (most recent call last)')) {
                $traceback = [$line];

                continue;
            }

            if (preg_match('/^(Error|ERROR)\b/', $line) === 1) {
                $errors[] = trim($line);
            }
        }

        if ($traceback !== null) {
            $errors[] = implode("\n", $traceback);
        }

        return array_values(array_unique($errors));
    }

    /**
     * Decode the JSON payload printed by a Python script through the
     * `@@LARAVEL_BLENDER_JSON@@` marker. When the marker is printed
     * multiple times, the last payload wins.
     *
     * @throws BlenderException
     */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        $payload = null;

        foreach (preg_split('/\R/', $this->output()) ?: [] as $line) {
            if (str_starts_with($line, self::JSON_MARKER)) {
                $payload = Str::after($line, self::JSON_MARKER);
            }
        }

        if ($payload === null) {
            throw new BlenderException('The Blender output does not contain a JSON payload.');
        }

        try {
            $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BlenderException('Unable to decode the JSON payload returned by Blender: '.$e->getMessage(), previous: $e);
        }

        return $key === null ? $data : data_get($data, $key, $default);
    }

    private function hasFatalMessages(): bool
    {
        $output = $this->combinedOutput();

        return array_any(self::FATAL_MESSAGES, fn (string $message): bool => str_contains($output, $message));
    }

    /**
     * Standard output and error output: Blender writes its messages to either.
     */
    private function combinedOutput(): string
    {
        return $this->output().PHP_EOL.$this->errorOutput();
    }
}
