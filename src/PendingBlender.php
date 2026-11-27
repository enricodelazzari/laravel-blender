<?php

declare(strict_types=1);

namespace Maize\Blender;

use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Maize\Blender\Enums\Engine;
use Maize\Blender\Enums\OutputFormat;
use Maize\Blender\Exceptions\InvalidArgument;

/**
 * Fluent builder for a single headless Blender invocation.
 *
 * Blender processes its command line arguments in order, so the builder
 * always emits them in a safe sequence: options, scene settings, Python
 * scripts, render actions and finally the script arguments after `--`.
 *
 * Values are never interpreted as Blender options: the opened file is
 * emitted as `./-file.blend` when its path starts with a dash, every other
 * value follows the option it belongs to, and NUL bytes are rejected.
 */
class PendingBlender
{
    use Conditionable;
    use Macroable;

    protected string $binary = 'blender';

    protected ?string $file = null;

    protected bool $factoryStartup = false;

    protected bool $allowAutoexec = false;

    protected bool $audio = false;

    protected ?string $engine = null;

    protected ?string $scene = null;

    protected ?string $output = null;

    protected ?string $format = null;

    protected ?bool $useExtension = null;

    protected ?int $threads = null;

    /** @var array<int, array{0: string, 1: string}> */
    protected array $python = [];

    protected bool $pythonExitCode = true;

    /** @var array<int, string> */
    protected array $render = [];

    /** @var array<int, string> */
    protected array $arguments = [];

    /** @var array<int, string> */
    protected array $extraOptions = [];

    protected ?int $timeout = 600;

    protected ?string $workingDirectory = null;

    /** @var array<string, string|false> */
    protected array $environment = [];

    /** @var array<int, Closure(PendingProcess): mixed> */
    protected array $processCallbacks = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->binary = (string) ($config['binary'] ?? 'blender');
        $this->timeout = isset($config['timeout']) && $config['timeout'] !== '' ? (int) $config['timeout'] : null;
        $this->threads = isset($config['threads']) && $config['threads'] !== '' ? (int) $config['threads'] : null;
        $this->factoryStartup = (bool) ($config['factory_startup'] ?? false);
        $this->allowAutoexec = (bool) ($config['allow_autoexec'] ?? false);
        $this->environment = (array) ($config['environment'] ?? []);
    }

    /**
     * Use a specific Blender executable.
     */
    public function binary(string $binary): static
    {
        $this->binary = $binary;

        return $this;
    }

    /**
     * The .blend file (or any file Blender can open as main file) to load.
     *
     * Relative paths starting with a dash (e.g. `-scene.blend`) are prefixed
     * with `./`, so Blender never reads them as command line options.
     */
    public function open(?string $file): static
    {
        if ($file !== null) {
            InvalidArgument::assertNoNullBytes($file, 'file path');
        }

        $this->file = $file;

        return $this;
    }

    /**
     * Ignore user preferences and the startup file.
     */
    public function factoryStartup(bool $enabled = true): static
    {
        $this->factoryStartup = $enabled;

        return $this;
    }

    /**
     * Allow scripts embedded in the .blend file to run automatically.
     * Never enable it for files you do not trust.
     */
    public function allowAutoexec(bool $enabled = true): static
    {
        $this->allowAutoexec = $enabled;

        return $this;
    }

    public function withAudio(bool $enabled = true): static
    {
        $this->audio = $enabled;

        return $this;
    }

    public function engine(Engine|string $engine): static
    {
        $this->engine = $engine instanceof Engine ? $engine->value : $engine;

        return $this;
    }

    public function scene(string $scene): static
    {
        $this->scene = $scene;

        return $this;
    }

    /**
     * Output path of the render. Use `#` as frame number placeholder
     * (e.g. `/renders/frame_####`) and `//` for paths relative to the blend file.
     */
    public function output(string $path): static
    {
        InvalidArgument::assertNoNullBytes($path, 'output path');

        $this->output = $path;

        return $this;
    }

    public function format(OutputFormat|string $format): static
    {
        $this->format = $format instanceof OutputFormat ? $format->value : strtoupper($format);

        return $this;
    }

    /**
     * Whether Blender should append the file extension to the output path.
     */
    public function useExtension(bool $enabled = true): static
    {
        $this->useExtension = $enabled;

        return $this;
    }

    /**
     * Number of threads, 0 means "all cores".
     */
    public function threads(?int $threads): static
    {
        $this->threads = $threads;

        return $this;
    }

    /**
     * Cycles render device (CPU, CUDA, OPTIX, HIP, ONEAPI, METAL).
     * Append `+CPU` to also use the CPU (e.g. `CUDA+CPU`).
     */
    public function cyclesDevice(string $device): static
    {
        return $this->withArguments(['--cycles-device', strtoupper($device)]);
    }

    /**
     * Run a Python script file.
     */
    public function python(string $path): static
    {
        InvalidArgument::assertNoNullBytes($path, 'Python script path');

        $this->python[] = ['--python', $path];

        return $this;
    }

    /**
     * Run a Python expression.
     */
    public function pythonExpression(string $code): static
    {
        $this->python[] = ['--python-expr', $code];

        return $this;
    }

    /**
     * Run a text block embedded in the blend file.
     */
    public function pythonText(string $name): static
    {
        $this->python[] = ['--python-text', $name];

        return $this;
    }

    /**
     * Make the process exit with a non-zero code when a Python script raises.
     * Enabled by default.
     */
    public function pythonExitCode(bool $enabled = true): static
    {
        $this->pythonExitCode = $enabled;

        return $this;
    }

    /**
     * Render the given frame(s). Supports negative and relative frames
     * (`+1`, `-1`) and ranges (`'1..10'`), as accepted by Blender's `-f`.
     */
    public function frame(int|string ...$frames): static
    {
        if ($frames === []) {
            throw new InvalidArgumentException('At least one frame is required.');
        }

        $this->render = ['--render-frame', implode(',', array_map('strval', $frames))];

        return $this;
    }

    /**
     * Render the whole animation, optionally overriding the frame range.
     */
    public function animation(?int $start = null, ?int $end = null, ?int $step = null): static
    {
        $render = [];

        if ($start !== null) {
            array_push($render, '--frame-start', (string) $start);
        }

        if ($end !== null) {
            array_push($render, '--frame-end', (string) $end);
        }

        if ($step !== null) {
            array_push($render, '--frame-jump', (string) $step);
        }

        $render[] = '--render-anim';

        $this->render = $render;

        return $this;
    }

    /**
     * Arguments passed to Python scripts after `--` (available in `sys.argv`).
     *
     * By default `['--name' => 'value']` is emitted as two arguments (`--name value`).
     * With `$inline` enabled it is emitted as a single `--name=value` argument,
     * which `argparse` parses correctly even when the value starts with a dash
     * (e.g. a user provided file named `-model.glb`).
     *
     * @param  array<int|string, scalar|null>  $arguments
     */
    public function withArguments(array $arguments, bool $inline = false): static
    {
        foreach ($arguments as $key => $value) {
            $value = match (true) {
                $value === null => null,
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };

            if (is_string($key) && $inline && $value !== null) {
                $this->arguments[] = $key.'='.$value;

                continue;
            }

            if (is_string($key)) {
                $this->arguments[] = $key;
            }

            if ($value !== null) {
                $this->arguments[] = $value;
            }
        }

        return $this;
    }

    /**
     * Append raw Blender options, emitted right before the render actions.
     *
     * @param  array<int, string>|string  $options
     */
    public function withOptions(array|string $options): static
    {
        array_push($this->extraOptions, ...(array) $options);

        return $this;
    }

    public function timeout(?int $seconds): static
    {
        $this->timeout = $seconds;

        return $this;
    }

    public function forever(): static
    {
        return $this->timeout(null);
    }

    public function path(?string $workingDirectory): static
    {
        $this->workingDirectory = $workingDirectory;

        return $this;
    }

    /**
     * @param  array<string, string|false>  $environment
     */
    public function env(array $environment): static
    {
        $this->environment = array_merge($this->environment, $environment);

        return $this;
    }

    /**
     * Customize the underlying Laravel pending process (e.g. `->tty()`, `->idleTimeout()`).
     *
     * @param  Closure(PendingProcess): mixed  $callback
     */
    public function tapProcess(Closure $callback): static
    {
        $this->processCallbacks[] = $callback;

        return $this;
    }

    /**
     * The full command line, as an array of arguments.
     *
     * @return array<int, string>
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        $command = [$this->binary, '--background'];

        if ($this->factoryStartup) {
            $command[] = '--factory-startup';
        }

        $command[] = $this->allowAutoexec ? '--enable-autoexec' : '--disable-autoexec';

        if (! $this->audio) {
            $command[] = '-noaudio';
        }

        if ($this->file !== null) {
            $command[] = self::positionalPath($this->file);
        }

        if ($this->scene !== null) {
            array_push($command, '--scene', $this->scene);
        }

        if ($this->engine !== null) {
            array_push($command, '--engine', $this->engine);
        }

        if ($this->output !== null) {
            array_push($command, '--render-output', $this->output);
        }

        if ($this->format !== null) {
            array_push($command, '--render-format', $this->format);
        }

        if ($this->useExtension !== null) {
            array_push($command, '--use-extension', $this->useExtension ? '1' : '0');
        }

        if ($this->threads !== null) {
            array_push($command, '--threads', (string) $this->threads);
        }

        if ($this->python !== [] && $this->pythonExitCode) {
            array_push($command, '--python-exit-code', '1');
        }

        foreach ($this->python as [$option, $value]) {
            array_push($command, $option, $value);
        }

        array_push($command, ...$this->extraOptions);
        array_push($command, ...$this->render);

        if ($this->arguments !== []) {
            array_push($command, '--', ...$this->arguments);
        }

        foreach ($command as $argument) {
            InvalidArgument::assertNoNullBytes($argument);
        }

        return $command;
    }

    /**
     * Make sure a path passed as positional argument is never read as an option:
     * `-scene.blend` becomes `./-scene.blend` (absolute paths never start with a dash).
     */
    protected static function positionalPath(string $path): string
    {
        return str_starts_with($path, '-') ? '.'.DIRECTORY_SEPARATOR.$path : $path;
    }

    /**
     * The full command line, escaped for a shell.
     */
    #[\NoDiscard]
    public function toCommand(): string
    {
        return implode(' ', array_map(
            fn (string $argument) => preg_match('/^[\w\/.:=+,-]+$/', $argument) === 1 ? $argument : escapeshellarg($argument),
            $this->toArray(),
        ));
    }

    /**
     * Run Blender and wait for it to finish.
     *
     * @param  (callable(string, string): mixed)|null  $output  Receives the output type ("out"/"err") and the buffer, in real time.
     */
    public function run(?callable $output = null): BlenderResult
    {
        return new BlenderResult($this->pendingProcess()->run($this->toArray(), $output));
    }

    /**
     * Start Blender asynchronously.
     *
     * @param  (callable(string, string): mixed)|null  $output
     */
    public function start(?callable $output = null): InvokedProcess
    {
        return $this->pendingProcess()->start($this->toArray(), $output);
    }

    /**
     * Run Blender and throw an exception when it fails.
     */
    public function runOrFail(?callable $output = null): BlenderResult
    {
        return $this->run($output)->throw();
    }

    public function pendingProcess(): PendingProcess
    {
        // Blender resolves relative file paths against $PWD rather than the actual
        // working directory, so keep it in sync with the directory the process runs in.
        $workingDirectory = $this->workingDirectory ?? getcwd();

        $process = Process::env([
            'LARAVEL_BLENDER_SCRIPTS' => dirname(__DIR__).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'scripts',
            ...($workingDirectory !== false ? ['PWD' => $workingDirectory] : []),
            ...$this->environment,
        ]);

        $this->timeout === null
            ? $process->forever()
            : $process->timeout($this->timeout);

        if ($this->workingDirectory !== null) {
            $process->path($this->workingDirectory);
        }

        foreach ($this->processCallbacks as $callback) {
            $callback($process);
        }

        return $process;
    }
}
