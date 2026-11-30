<?php

declare(strict_types=1);

namespace Maize\Blender\Testing;

use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Support\Facades\Process;
use Maize\Blender\Blender;
use Maize\Blender\BlenderResult;
use Maize\Blender\PendingBlender;
use Maize\Blender\Support\ConfigValue;
use PHPUnit\Framework\Assert as PHPUnit;
use RuntimeException;

/**
 * A drop-in replacement of {@see Blender} that never runs Blender:
 * every invocation is recorded, answered with a fake result and can be
 * asserted afterwards.
 */
class BlenderFake extends Blender
{
    /** @var array<int, RecordedInvocation> */
    protected array $recorded = [];

    /** @var array<string, mixed> */
    protected array $stubs = [];

    protected ?Closure $resolver = null;

    protected bool $preventStray = false;

    protected string $fakeVersion = '4.2.0';

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|Closure|null  $results  Fake results by pattern (opened file, script path or name, command line;
     *                                                      `*` wildcards), or a closure receiving the {@see RecordedInvocation}.
     */
    public function __construct(array $config = [], array|Closure|null $results = null)
    {
        parent::__construct($config);

        $this->fake($results);
    }

    /**
     * Build a fake Blender result.
     *
     * @param  array<int, string>  $savedFiles  Reported as `Saved: '...'` lines.
     */
    public static function result(string $output = '', string $errorOutput = '', int $exitCode = 0, mixed $json = null, array $savedFiles = []): BlenderResult
    {
        $lines = $output === '' ? [] : [rtrim($output, "\r\n")];

        foreach ($savedFiles as $file) {
            $lines[] = "Saved: '{$file}'";
        }

        if ($json !== null) {
            $lines[] = BlenderResult::JSON_MARKER.json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return new BlenderResult(Process::result(
            $lines === [] ? '' : implode(PHP_EOL, $lines).PHP_EOL,
            $errorOutput,
            $exitCode,
        ));
    }

    /**
     * Configure the fake results.
     *
     * @param  array<string, mixed>|Closure|null  $results
     */
    public function fake(array|Closure|null $results = null): static
    {
        if ($results instanceof Closure) {
            $this->resolver = $results;
        } else {
            $this->stubs = [...$this->stubs, ...($results ?? [])];
        }

        return $this;
    }

    /**
     * Throw when an invocation has no matching fake result.
     */
    public function preventStrayInvocations(bool $prevent = true): static
    {
        $this->preventStray = $prevent;

        return $this;
    }

    public function fakeVersion(string $version): static
    {
        $this->fakeVersion = $version;

        return $this;
    }

    #[\Override]
    public function make(): PendingBlender
    {
        return new FakePendingBlender($this->config, $this);
    }

    #[\Override]
    public function version(): string
    {
        return $this->fakeVersion;
    }

    #[\Override]
    public function available(): bool
    {
        return true;
    }

    /**
     * @return array<int, RecordedInvocation>
     */
    public function recorded(?Closure $callback = null): array
    {
        return array_values(array_filter(
            $this->recorded,
            fn (RecordedInvocation $invocation): bool => $callback === null || (bool) $callback($invocation),
        ));
    }

    /**
     * @internal
     */
    public function handle(PendingBlender $pending, ?callable $output = null, bool $async = false): BlenderResult
    {
        // Record a snapshot, with the version pinned: later changes to the pending invocation
        // or to the fake version do not alter what was run.
        $invocation = new RecordedInvocation((clone $pending)->usingVersion($pending->blenderVersion()), $async);
        $this->recorded[] = $invocation;

        $result = $this->resultFor($invocation);

        if ($output !== null) {
            if ($result->output() !== '') {
                $output('out', $result->output());
            }

            if ($result->errorOutput() !== '') {
                $output('err', $result->errorOutput());
            }
        }

        return $result;
    }

    /**
     * @internal
     */
    public function handleAsync(PendingBlender $pending, ?callable $output = null): InvokedProcess
    {
        $result = $this->handle($pending, $output, true);

        return new FakeInvokedProcess(
            $pending->toCommand(),
            Process::describe()->output($result->output())->errorOutput($result->errorOutput())->exitCode($result->exitCode() ?? 0),
        );
    }

    public function assertRan(Closure|string $callback): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded($this->matcher($callback)),
            'An expected Blender invocation was not run.',
        );
    }

    public function assertRanTimes(Closure|string $callback, int $times = 1): void
    {
        $count = count($this->recorded($this->matcher($callback)));

        PHPUnit::assertSame($times, $count, "An expected Blender invocation was run {$count} times instead of {$times} times.");
    }

    public function assertNotRan(Closure|string $callback): void
    {
        PHPUnit::assertSame([], $this->recorded($this->matcher($callback)), 'An unexpected Blender invocation was run.');
    }

    public function assertNothingRan(): void
    {
        PHPUnit::assertSame([], $this->recorded, 'Unexpected Blender invocations were run: '.count($this->recorded).'.');
    }

    public function assertRendered(?string $file = null, ?Closure $callback = null): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->renders()
                && ($file === null || $invocation->file() === $file)
                && ($callback === null || (bool) $callback($invocation))),
            'An expected Blender render was not run.',
        );
    }

    /**
     * Assert that a video was rendered, optionally of the given file and to the given path.
     */
    public function assertRenderedVideo(?string $file = null, ?string $output = null): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->rendersVideo()
                && ($file === null || $invocation->file() === $file)
                && ($output === null || $invocation->videoPath() === $output)),
            'An expected Blender video render was not run.',
        );
    }

    public function assertConverted(string $input, string $output): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->isConversion()
                && (($invocation->input() === $input && $invocation->argument('--output') === $output)
                    || ($invocation->conversions()[$input] ?? null) === $output)),
            "The expected conversion of [{$input}] to [{$output}] was not run.",
        );
    }

    public function assertInspected(string $file): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->isInspection() && $invocation->input() === $file),
            "The expected inspection of [{$file}] was not run.",
        );
    }

    public function assertThumbnailed(string $input, ?string $output = null): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->isThumbnail()
                && $invocation->input() === $input
                && ($output === null || $invocation->stillPath() === $output || in_array($output, $invocation->viewPaths(), true))),
            "The expected thumbnail of [{$input}] was not rendered.",
        );
    }

    public function assertScriptRan(string $path): void
    {
        PHPUnit::assertNotEmpty(
            $this->recorded(fn (RecordedInvocation $invocation): bool => $invocation->ranScript($path)),
            "The expected script [{$path}] was not run.",
        );
    }

    protected function matcher(Closure|string $callback): Closure
    {
        return is_string($callback)
            ? fn (RecordedInvocation $invocation): bool => $invocation->matches($callback)
            : $callback;
    }

    protected function resultFor(RecordedInvocation $invocation): BlenderResult
    {
        if ($this->resolver !== null) {
            $result = $this->normalize(($this->resolver)($invocation), $invocation);

            if ($result !== null) {
                return $result;
            }
        }

        foreach ($this->stubs as $pattern => $stub) {
            if ($invocation->matches((string) $pattern)) {
                return $this->normalize($stub, $invocation) ?? $this->defaultResult($invocation);
            }
        }

        if ($this->preventStray) {
            throw new RuntimeException('Attempted Blender invocation without a matching fake result: '.$invocation->commandLine());
        }

        return $this->defaultResult($invocation);
    }

    /**
     * Build a result from the arguments of `result()`, given by name or by position.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    protected static function resultFromArray(array $arguments): BlenderResult
    {
        if (array_is_list($arguments)) {
            $arguments = array_combine(
                array_slice(['output', 'errorOutput', 'exitCode', 'json', 'savedFiles'], 0, count($arguments)),
                array_slice($arguments, 0, 5),
            );
        }

        $savedFiles = $arguments['savedFiles'] ?? [];

        return static::result(
            output: ConfigValue::string($arguments, 'output', ''),
            errorOutput: ConfigValue::string($arguments, 'errorOutput', ''),
            exitCode: ConfigValue::int($arguments, 'exitCode', 0),
            json: $arguments['json'] ?? null,
            savedFiles: is_array($savedFiles) ? array_values(array_filter($savedFiles, is_string(...))) : [],
        );
    }

    protected function normalize(mixed $value, RecordedInvocation $invocation): ?BlenderResult
    {
        if ($value instanceof Closure) {
            $value = $value($invocation);
        }

        return match (true) {
            $value instanceof BlenderResult => $value,
            $value instanceof ProcessResult => new BlenderResult($value),
            is_string($value) => static::result($value),
            is_array($value) => static::resultFromArray($value),
            default => null,
        };
    }

    protected function defaultResult(RecordedInvocation $invocation): BlenderResult
    {
        if ($invocation->isConversion() && ($conversions = $invocation->conversions()) !== []) {
            return static::result(
                json: ['conversions' => array_map(
                    fn (string $input, string $output): array => ['input' => $input, 'output' => $output],
                    array_keys($conversions),
                    $conversions,
                )],
                savedFiles: array_values($conversions),
            );
        }

        if ($invocation->isConversion()) {
            return static::result(json: ['output' => $invocation->argument('--output')]);
        }

        if ($invocation->isInspection()) {
            return static::result(json: ['scenes' => [], 'objects' => [], 'materials' => []]);
        }

        if (($still = $invocation->stillPath()) !== null) {
            return static::result(json: ['output' => $still], savedFiles: [$still]);
        }

        if (($views = $invocation->viewPaths()) !== []) {
            return static::result(
                json: ['outputs' => array_map(fn (string $path): array => ['output' => $path], $views)],
                savedFiles: $views,
            );
        }

        if (($video = $invocation->videoPath()) !== null) {
            return static::result(json: ['output' => $video], savedFiles: [$video]);
        }

        return static::result('Blender quit');
    }
}
