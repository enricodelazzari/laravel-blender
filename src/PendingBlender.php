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
use Maize\Blender\Concurrency\ConcurrencyLimit;
use Maize\Blender\Enums\Engine;
use Maize\Blender\Enums\LightType;
use Maize\Blender\Enums\OutputFormat;
use Maize\Blender\Enums\VideoCodec;
use Maize\Blender\Enums\VideoQuality;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\UnsupportedFormat;
use Maize\Blender\Progress\FrameCount;
use Maize\Blender\Progress\RenderProgress;
use Maize\Blender\Support\ConfigValue;
use Maize\Blender\Support\InvocationObserver;
use Maize\Blender\Support\VersionCache;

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

    /**
     * Version of the binary, when known in advance (or a callback receiving the binary).
     *
     * @var string|(Closure(string): string)|null
     */
    protected string|Closure|null $blenderVersion = null;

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

    /**
     * Render settings applied by a generated Python step.
     *
     * @var array<string, mixed>
     */
    protected array $renderSettings = [];

    /**
     * Changes to the lights, the world and the materials, applied in order by a generated Python step.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $sceneOverrides = [];

    /**
     * Exact path of the image rendered by `renderStill()`.
     */
    protected ?string $still = null;

    /**
     * The points of view rendered by `renderViews()`, each one to its exact path.
     *
     * @var array<int, array{path: string, elevation: float, azimuth: float, margin: float, lens: float|null, transparent: bool|null}>|null
     */
    protected ?array $views = null;

    /**
     * The video rendered by `renderVideo()`: its exact path and settings.
     *
     * @var array{path: string, codec: string|null, fps: int|null, quality: string|null, start: int|null, end: int|null, step: int|null}|null
     */
    protected ?array $video = null;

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

    /** @var array<int, Closure(RenderProgress): mixed> */
    protected array $progressCallbacks = [];

    /** @var array<int, Closure(string, RenderProgress): mixed> */
    protected array $frameSavedCallbacks = [];

    protected ConcurrencyLimit $concurrency;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->binary = ConfigValue::string($config, 'binary', 'blender');
        $this->timeout = ConfigValue::nullableInt($config, 'timeout');
        $this->threads = ConfigValue::nullableInt($config, 'threads');
        $this->factoryStartup = ConfigValue::bool($config, 'factory_startup', false);
        $this->allowAutoexec = ConfigValue::bool($config, 'allow_autoexec', false);
        $this->environment = ConfigValue::environment($config, 'environment');
        $this->concurrency = ConcurrencyLimit::fromConfig($config);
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

    /**
     * The render engine. EEVEE (`Engine::Eevee`, `BLENDER_EEVEE` or `BLENDER_EEVEE_NEXT`)
     * is emitted with the identifier of the Blender version in use, detected when
     * the command is built (see `usingVersion()`).
     */
    public function engine(Engine|string $engine): static
    {
        $this->engine = $engine instanceof Engine ? $engine->value : $engine;

        return $this;
    }

    /**
     * Declare the version of the Blender binary (e.g. "4.2.3"), or a callback receiving
     * the binary and returning it, instead of detecting it by running `blender --version`.
     *
     * @param  string|(Closure(string): string)|null  $version
     */
    public function usingVersion(string|Closure|null $version): static
    {
        $this->blenderVersion = $version;

        return $this;
    }

    /**
     * The version of the Blender binary this invocation runs (e.g. "4.2.3"):
     * the one given to `usingVersion()` or the detected one, cached in memory per binary.
     *
     * @throws BlenderException When the version cannot be detected.
     */
    public function blenderVersion(): string
    {
        if ($this->blenderVersion instanceof Closure) {
            return ($this->blenderVersion)($this->binary);
        }

        return $this->blenderVersion ?? VersionCache::remember($this->binary, fn (): string => $this->detectVersion());
    }

    /**
     * Run `blender --version`, without the process customizations of this invocation.
     */
    protected function detectVersion(): string
    {
        $pending = clone $this;
        $pending->processCallbacks = [];

        $result = $pending->timeout(60)->pendingProcess()->run([$this->binary, '--version']);

        if (! $result->successful() || preg_match('/Blender\s+(\d+\.\d+(?:\.\d+)?)/', $result->output(), $matches) !== 1) {
            throw new BlenderException(sprintf(
                'Unable to detect the Blender version using the binary [%s]. %s',
                $this->binary,
                trim($result->errorOutput() ?: $result->output()),
            ));
        }

        return $matches[1];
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
        $this->still = $this->video = $this->views = null;

        return $this;
    }

    /**
     * Render the whole animation, optionally overriding the frame range.
     */
    public function animation(?int $start = null, ?int $end = null, ?int $step = null): static
    {
        $render = [];

        foreach (['--frame-start' => $start, '--frame-end' => $end, '--frame-jump' => $step] as $option => $value) {
            if ($value !== null) {
                array_push($render, $option, (string) $value);
            }
        }

        $this->render = [...$render, '--render-anim'];
        $this->still = $this->video = $this->views = null;

        return $this;
    }

    /**
     * Render the current frame and save it to exactly the given path: no frame
     * number is added and the image format is guessed from the extension
     * (png, jpg, webp, tiff, exr, ...). Replaces `frame()`, `animation()`, `renderVideo()` and `renderViews()`.
     */
    public function renderStill(string $path): static
    {
        $this->still = $path;
        $this->render = [];
        $this->video = $this->views = null;

        return $this;
    }

    /**
     * Render the current frame from several points of view, each one saved to exactly its path
     * (the format is guessed from the extension): for every view the camera of the scene is
     * pointed at the visible objects from the given angles (degrees: azimuth 0 is the front view,
     * elevation 90 the top view) and moved to fit them, keeping a margin (fraction of the image).
     * The lights added by the thumbnails follow it. Replaces `frame()`, `animation()`, `renderStill()` and `renderVideo()`.
     *
     * @param  array<int, array{path: string, elevation?: float, azimuth?: float, margin?: float, lens?: float|null, transparent?: bool|null}>  $views
     */
    public function renderViews(array $views): static
    {
        if ($views === []) {
            throw new InvalidArgumentException('At least one view is required.');
        }

        $this->views = array_map(function (array $view): array {
            InvalidArgument::assertNoNullBytes($view['path'], 'view path');

            if (($view['lens'] ?? null) !== null && $view['lens'] <= 0) {
                throw new InvalidArgumentException('The focal length of a view must be greater than 0.');
            }

            return [
                'path' => $view['path'],
                'elevation' => $view['elevation'] ?? 25.0,
                'azimuth' => $view['azimuth'] ?? 35.0,
                'margin' => $view['margin'] ?? 0.08,
                'lens' => $view['lens'] ?? null,
                'transparent' => $view['transparent'] ?? null,
            ];
        }, array_values($views));
        $this->render = [];
        $this->still = $this->video = null;

        return $this;
    }

    /**
     * Render the animation into a single video file, saved to exactly the given path
     * (no frame range is added). The container is guessed from the extension
     * (mp4, mkv, mov, webm, ogv, avi) and the codec defaults to the usual one of the
     * container (H.264, VP9 for webm, Theora for ogv, MPEG-4 for avi).
     * Null values keep the settings of the scene. Replaces `frame()`, `animation()`, `renderStill()` and `renderViews()`.
     *
     * The Blender build must include FFmpeg, as the official builds do.
     */
    public function renderVideo(
        string $path,
        ?int $start = null,
        ?int $end = null,
        ?int $step = null,
        ?int $fps = null,
        VideoCodec|string|null $codec = null,
        VideoQuality|string|null $quality = null,
    ): static {
        InvalidArgument::assertNoNullBytes($path, 'video path');

        $extension = pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...);

        if (! in_array($extension, Blender::VIDEO_FORMATS, true)) {
            throw UnsupportedFormat::forExtension($extension, Blender::VIDEO_FORMATS);
        }

        if ($start !== null && $end !== null && $end < $start) {
            throw new InvalidArgumentException('The last frame of the video cannot come before the first one.');
        }

        if ($step !== null && $step < 1) {
            throw new InvalidArgumentException('The frame step must be at least 1.');
        }

        if ($fps !== null && $fps < 1) {
            throw new InvalidArgumentException('The frame rate must be at least 1 frame per second.');
        }

        $this->video = [
            'path' => $path,
            'codec' => $codec instanceof VideoCodec ? $codec->value : ($codec === null ? null : strtoupper($codec)),
            'fps' => $fps,
            'quality' => $quality instanceof VideoQuality ? $quality->value : ($quality === null ? null : strtoupper($quality)),
            'start' => $start,
            'end' => $end,
            'step' => $step,
        ];
        $this->render = [];
        $this->still = $this->views = null;

        return $this;
    }

    /**
     * Output resolution, in pixels, and its scale percentage.
     */
    public function resolution(int $x, int $y, int $percentage = 100): static
    {
        if ($x < 1 || $y < 1 || $x > 65536 || $y > 65536) {
            throw new InvalidArgumentException('The resolution must be between 1 and 65536 pixels.');
        }

        if ($percentage < 1 || $percentage > 32767) {
            throw new InvalidArgumentException('The resolution percentage must be between 1 and 32767.');
        }

        return $this->renderSetting('resolution', [$x, $y, $percentage]);
    }

    /**
     * Number of render samples, for both Cycles and EEVEE.
     */
    public function samples(int $samples): static
    {
        if ($samples < 1) {
            throw new InvalidArgumentException('The number of samples must be at least 1.');
        }

        return $this->renderSetting('samples', $samples);
    }

    /**
     * Name of the camera object to render from.
     */
    public function camera(string $name): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('The camera name cannot be empty.');
        }

        return $this->renderSetting('camera', $name);
    }

    /**
     * Render a transparent background (and store the alpha channel when the format supports it).
     */
    public function transparent(bool $enabled = true): static
    {
        return $this->renderSetting('transparent', $enabled);
    }

    /**
     * Enable or disable Cycles denoising. It stays disabled, with a warning,
     * when the Blender build has no OpenImageDenoise support.
     */
    public function denoise(bool $enabled = true): static
    {
        return $this->renderSetting('denoise', $enabled);
    }

    /**
     * Quality of lossy output formats (JPEG, WEBP), from 0 to 100.
     */
    public function quality(int $quality): static
    {
        if ($quality < 0 || $quality > 100) {
            throw new InvalidArgumentException('The quality must be between 0 and 100.');
        }

        return $this->renderSetting('quality', $quality);
    }

    /**
     * Color management view transform (e.g. "Standard", "Filmic", "AgX") and optional look.
     */
    public function viewTransform(string $transform, ?string $look = null): static
    {
        $this->renderSetting('view_transform', $transform);

        return $look === null ? $this : $this->renderSetting('look', $look);
    }

    /**
     * The render settings set with the fluent methods (resolution, samples, ...).
     *
     * @return array<string, mixed>
     */
    public function renderSettings(): array
    {
        return $this->renderSettings;
    }

    protected function renderSetting(string $key, mixed $value): static
    {
        $this->renderSettings[$key] = $value;

        return $this;
    }

    /**
     * Light the scene with a uniform background color (RGB, linear, from 0 to 1),
     * replacing the background of the world (a world is created when the scene has none).
     *
     * @param  array<int, int|float>  $color
     */
    public function background(array $color, float $strength = 1.0): static
    {
        return $this->sceneOverride('background', [
            'color' => self::color($color, 'background color'),
            'strength' => self::notNegative($strength, 'background strength'),
        ]);
    }

    /**
     * Light the scene with an environment image (e.g. an HDRI in equirectangular projection),
     * rotated around the vertical axis by the given degrees.
     */
    public function environment(string $path, float $strength = 1.0, float $rotation = 0.0): static
    {
        InvalidArgument::assertNoNullBytes($path, 'environment image path');

        return $this->sceneOverride('environment', [
            'path' => $path,
            'strength' => self::notNegative($strength, 'environment strength'),
            'rotation' => $rotation,
        ]);
    }

    /**
     * Change the energy (watts, W/m² for sun lights) and/or the color (RGB) of an existing light.
     *
     * @param  array<int, int|float>|null  $color
     */
    public function light(string $name, ?float $energy = null, ?array $color = null): static
    {
        return $this->sceneOverride('light', [
            'name' => self::name($name, 'light'),
            'energy' => $energy === null ? null : self::notNegative($energy, 'light energy'),
            'color' => $color === null ? null : self::color($color, 'light color'),
        ]);
    }

    /**
     * Add a light at the given location (4, -4, 6 by default), pointing to the target (the origin by default).
     * Energy is in watts (W/m² for sun lights), size is the angle in degrees of sun lights
     * and the radius (or the size, for area lights) in meters of the others.
     *
     * @param  array<int, int|float>|null  $location
     * @param  array<int, int|float>|null  $target
     * @param  array<int, int|float>|null  $color
     */
    public function addLight(
        LightType|string $type = LightType::Point,
        ?array $location = null,
        ?array $target = null,
        ?float $energy = null,
        ?array $color = null,
        ?float $size = null,
        ?string $name = null,
    ): static {
        $type = $type instanceof LightType ? $type : (LightType::tryFrom(strtoupper($type))
            ?? throw new InvalidArgumentException(sprintf('Unknown light type [%s]: use SUN, POINT, SPOT or AREA.', $type)));

        return $this->sceneOverride('add_light', [
            'type' => $type->value,
            'location' => $location === null ? null : self::vector($location, 'light location'),
            'target' => $target === null ? null : self::vector($target, 'light target'),
            'energy' => $energy === null ? null : self::notNegative($energy, 'light energy'),
            'color' => $color === null ? null : self::color($color, 'light color'),
            'size' => $size === null ? null : self::notNegative($size, 'light size'),
            'name' => $name === null ? null : self::name($name, 'light'),
        ]);
    }

    /**
     * Hide the lights of the scene from the render (lights added afterwards with `addLight()` are kept).
     */
    public function withoutLights(): static
    {
        return $this->sceneOverride('hide_lights', []);
    }

    /**
     * Set the base color (RGB or RGBA, linear, from 0 to 1) of a material.
     *
     * @param  array<int, int|float>  $color
     */
    public function materialColor(string $material, array $color): static
    {
        return $this->sceneOverride('material', [
            'name' => self::name($material, 'material'),
            'color' => self::color($color, 'material color', alpha: true),
        ]);
    }

    /**
     * Use the given material for every material slot of an object.
     */
    public function assignMaterial(string $object, string $material): static
    {
        return $this->sceneOverride('assign', [
            'object' => self::name($object, 'object'),
            'material' => self::name($material, 'material'),
        ]);
    }

    /**
     * The changes to the lights, the world and the materials, in the order they are applied.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sceneOverrides(): array
    {
        return $this->sceneOverrides;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function sceneOverride(string $action, array $values): static
    {
        $this->sceneOverrides[] = ['action' => $action, ...$values];

        return $this;
    }

    /**
     * @param  array<int, int|float>  $color
     * @return array<int, float>
     */
    private static function color(array $color, string $what, bool $alpha = false): array
    {
        $components = self::numbers($color);

        if ($components === null || (count($components) !== 3 && ! ($alpha && count($components) === 4)) || min($components) < 0) {
            throw new InvalidArgumentException(sprintf(
                'The %s must be a list of %s non-negative numbers.',
                $what,
                $alpha ? '3 (RGB) or 4 (RGBA)' : '3 (RGB)',
            ));
        }

        return $components;
    }

    /**
     * @param  array<int, int|float>  $vector
     * @return array<int, float>
     */
    private static function vector(array $vector, string $what): array
    {
        $components = self::numbers($vector);

        if ($components === null || count($components) !== 3) {
            throw new InvalidArgumentException(sprintf('The %s must be a list of 3 numbers (x, y, z).', $what));
        }

        return $components;
    }

    /**
     * The values as floats, or null when they are not a list of finite numbers.
     *
     * @param  array<mixed>  $values
     * @return array<int, float>|null
     */
    private static function numbers(array $values): ?array
    {
        if (! array_is_list($values)) {
            return null;
        }

        $numbers = [];

        foreach ($values as $value) {
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
                return null;
            }

            $numbers[] = (float) $value;
        }

        return $numbers;
    }

    private static function notNegative(float $value, string $what): float
    {
        if ($value < 0 || ! is_finite($value)) {
            throw new InvalidArgumentException(sprintf('The %s must be a non-negative number.', $what));
        }

        return $value;
    }

    private static function name(string $name, string $what): string
    {
        if ($name === '') {
            throw new InvalidArgumentException(sprintf('The %s name cannot be empty.', $what));
        }

        return $name;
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
     * Report the render progress, parsed in real time from Blender's output.
     *
     * @param  Closure(RenderProgress): mixed  $callback
     */
    public function onProgress(Closure $callback): static
    {
        $this->progressCallbacks[] = $callback;

        return $this;
    }

    /**
     * Called for each file saved by Blender (`Saved: '...'`), e.g. every rendered frame.
     *
     * @param  Closure(string, RenderProgress): mixed  $callback  Receives the path of the file and the progress.
     */
    public function onFrameSaved(Closure $callback): static
    {
        $this->frameSavedCallbacks[] = $callback;

        return $this;
    }

    /**
     * Maximum number of Blender processes running at the same time (null for no limit),
     * overriding the `concurrency.limit` config. Slots are shared by every invocation:
     * use the same limit everywhere.
     */
    public function concurrencyLimit(?int $limit): static
    {
        $this->concurrency = $this->concurrency->withLimit($limit);

        return $this;
    }

    /**
     * Run without waiting for (or taking) a concurrency slot.
     */
    public function withoutConcurrencyLimit(): static
    {
        return $this->concurrencyLimit(null);
    }

    /**
     * Seconds to wait for a free concurrency slot before throwing
     * a {@see ConcurrencyLimitReached} exception (0 to try once).
     */
    public function waitForSlot(int $seconds): static
    {
        $this->concurrency = $this->concurrency->withWait($seconds);

        return $this;
    }

    /**
     * Run only when no other Blender process is running (it takes every concurrency slot),
     * e.g. for a render that needs all the memory. Has no effect without a concurrency limit.
     */
    public function exclusive(bool $exclusive = true): static
    {
        $this->concurrency = $this->concurrency->withExclusive($exclusive);

        return $this;
    }

    /**
     * The concurrency settings of this invocation.
     */
    public function concurrency(): ConcurrencyLimit
    {
        return $this->concurrency;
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
            array_push($command, '--engine', $this->engineIdentifier($this->engine));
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

        $python = $this->pythonSteps();

        if ($python !== [] && $this->pythonExitCode) {
            array_push($command, '--python-exit-code', '1');
        }

        foreach ($python as [$option, $value]) {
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
     * The engine identifier accepted by the binary: the version is detected only for EEVEE.
     * When it cannot be detected the engine is passed as given, and Blender reports the error.
     */
    protected function engineIdentifier(string $engine): string
    {
        if (! Engine::isEevee($engine)) {
            return $engine;
        }

        try {
            return Engine::identifierFor($engine, $this->blenderVersion());
        } catch (BlenderException) {
            return $engine;
        }
    }

    /**
     * The Python steps: the user scripts, then the generated steps applying the scene overrides
     * and the render settings, and rendering the still image, the video or the views, if any.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    protected function pythonSteps(): array
    {
        $steps = $this->python;

        if ($this->sceneOverrides !== []) {
            $steps[] = ['--python-expr', $this->helperCall('apply_scene_overrides', [
                'overrides' => $this->sceneOverrides,
                'scene_name' => $this->scene,
            ])];
        }

        if ($this->renderSettings !== []) {
            $steps[] = ['--python-expr', $this->helperCall('apply_render_settings', [
                ...$this->renderSettings,
                'scene' => $this->scene,
            ])];
        }

        if ($this->still !== null) {
            $steps[] = ['--python-expr', $this->helperCall('render_still', [
                'path' => $this->still,
                'scene_name' => $this->scene,
            ])];
        }

        if ($this->views !== null) {
            $steps[] = ['--python-expr', $this->helperCall('render_views', [
                'views' => $this->views,
                'scene_name' => $this->scene,
            ])];
        }

        if ($this->video !== null) {
            $steps[] = ['--python-expr', $this->helperCall('render_video', [
                ...$this->video,
                'scene_name' => $this->scene,
            ])];
        }

        return $steps;
    }

    /**
     * Python code calling a function of the bundled `laravel_blender` module.
     * Values are passed as base64 encoded JSON, so they are never interpreted as code.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function helperCall(string $function, array $arguments): string
    {
        return sprintf(
            'import base64, sys; sys.path.insert(0, base64.b64decode("%s").decode("utf-8")); import laravel_blender as lb; lb.%s(**lb.decode("%s"))',
            base64_encode(self::scriptsDirectory()),
            $function,
            base64_encode(json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        );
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
     * Directory of the bundled Python scripts (the `laravel_blender` module).
     */
    private static function scriptsDirectory(): string
    {
        return dirname(__DIR__).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'scripts';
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
     * With a concurrency limit, it first waits for a free slot: the events
     * ({@see Events\BlenderStarted} and the finished/failed ones) are fired once it runs.
     *
     * @param  (callable(string, string): mixed)|null  $output  Receives the output type ("out"/"err") and the buffer, in real time.
     *
     * @throws ConcurrencyLimitReached When no slot became available in time.
     */
    public function run(?callable $output = null): BlenderResult
    {
        $command = $this->toArray();

        return $this->concurrency->run(
            fn (): BlenderResult => $this->observer($output)->run(
                fn (?callable $output): BlenderResult => new BlenderResult($this->pendingProcess()->run($command, $output)),
            ),
            $this->timeout,
        );
    }

    /**
     * Start Blender asynchronously. The finished and failed events are fired by `wait()` on the returned process.
     *
     * With a concurrency limit, it first waits for a free slot, held until the process
     * ends: call `wait()` (or check `running()`) on the returned process to release it.
     *
     * @param  (callable(string, string): mixed)|null  $output
     *
     * @throws ConcurrencyLimitReached When no slot became available in time.
     */
    public function start(?callable $output = null): InvokedProcess
    {
        $command = $this->toArray();

        return $this->concurrency->start(
            fn (): InvokedProcess => $this->observer($output)->start(
                fn (?callable $output): InvokedProcess => $this->pendingProcess()->start($command, $output),
            ),
            $this->timeout,
        );
    }

    /**
     * Run Blender and throw an exception when it fails.
     */
    public function runOrFail(?callable $output = null): BlenderResult
    {
        return $this->run($output)->throw();
    }

    /**
     * Observes an invocation: composes the output callback (render progress + the given callback) and fires the events.
     *
     * @param  (callable(string, string): mixed)|null  $output
     */
    protected function observer(?callable $output): InvocationObserver
    {
        return new InvocationObserver(
            $this,
            $output,
            $this->progressCallbacks,
            $this->frameSavedCallbacks,
            match (true) {
                $this->views !== null => count($this->views),
                $this->video !== null => FrameCount::ofRange($this->video['start'], $this->video['end'], $this->video['step']),
                default => FrameCount::of($this->render, $this->still !== null),
            },
        );
    }

    public function pendingProcess(): PendingProcess
    {
        // Blender resolves relative file paths against $PWD rather than the actual
        // working directory, so keep it in sync with the directory the process runs in.
        $workingDirectory = $this->workingDirectory ?? getcwd();

        $process = Process::env([
            'LARAVEL_BLENDER_SCRIPTS' => self::scriptsDirectory(),
            ...($workingDirectory !== false ? ['PWD' => $workingDirectory] : []),
            ...$this->environment,
        ]);

        if ($this->timeout === null) {
            $process->forever();
        } else {
            $process->timeout($this->timeout);
        }

        if ($this->workingDirectory !== null) {
            $process->path($this->workingDirectory);
        }

        foreach ($this->processCallbacks as $callback) {
            $callback($process);
        }

        return $process;
    }
}
