<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Maize\Blender\Events\BlenderFailed;
use Maize\Blender\Events\BlenderFinished;
use Maize\Blender\Events\BlenderStarted;
use Maize\Blender\Facades\Blender;
use Maize\Blender\Progress\RenderProgress;

/*
 * These tests run the real Blender binary and are skipped when it is not installed.
 */

beforeEach(function () {
    config()->set('blender.timeout', 120);

    requiresBlender();

    $this->directory = temporaryDirectory();

    Blender::python(sprintf(
        'import bpy; bpy.ops.wm.save_as_mainfile(filepath=%s)',
        json_encode($this->directory.'/cube.blend', JSON_UNESCAPED_SLASHES),
    ))->factoryStartup()->run()->throw();
});

it('detects the version of the real binary', function () {
    expect(Blender::version())->toMatch('/^\d+\.\d+/');
});

it('inspects a blend file', function () {
    $info = Blender::inspect($this->directory.'/cube.blend');

    expect($info['scenes'][0]['name'])->toBe('Scene')
        ->and(collect($info['objects'])->pluck('name'))->toContain('Cube', 'Camera', 'Light')
        ->and(collect($info['objects'])->firstWhere('name', 'Cube')['mesh']['vertices'])->toBe(8);
});

it('converts between formats', function (string $format) {
    $output = Blender::convert($this->directory.'/cube.blend', $this->directory."/cube.{$format}");

    expect($output)->toBeFile();

    $info = Blender::inspect($output);

    expect(collect($info['objects'])->where('type', 'MESH'))->not->toBeEmpty();
})->with(['obj', 'stl', 'ply', 'glb', 'fbx']);

it('converts several files in a single process', function () {
    $obj = Blender::convert($this->directory.'/cube.blend', $this->directory.'/cube.obj');
    copy($this->directory.'/cube.blend', $this->directory.'/-cube.blend');

    $converted = Blender::convertMany([
        $this->directory.'/cube.blend' => $this->directory.'/batch/cube.glb',
        $obj => $this->directory.'/batch/cube.stl',
        $this->directory.'/-cube.blend' => $this->directory.'/batch/-cube.fbx',
    ]);

    expect(slashes(array_values($converted)))->toBe(slashes([
        $this->directory.'/batch/cube.glb',
        $this->directory.'/batch/cube.stl',
        $this->directory.'/batch/-cube.fbx',
    ]));

    foreach ($converted as $output) {
        expect($output)->toBeFile()
            ->and(collect(Blender::inspect($output)['objects'])->where('type', 'MESH'))->not->toBeEmpty();
    }
});

it('reports the failed conversions and converts the others', function () {
    $result = Blender::conversions([
        $this->directory.'/missing.obj' => $this->directory.'/batch/missing.glb',
        $this->directory.'/cube.blend' => $this->directory.'/batch/cube.ply',
    ])->run();

    expect($result->failed())->toBeTrue()
        ->and(implode("\n", $result->errors()))->toContain('1 of 2 conversions failed')
        ->and($result->json('conversions.0.error'))->toContain('File not found')
        ->and($result->json('conversions.1'))->not->toHaveKey('error')
        ->and($this->directory.'/batch/cube.ply')->toBeFile();
});

it('returns data from python scripts', function () {
    $result = Blender::python(
        'import bpy, sys, json; args = sys.argv[sys.argv.index("--") + 1:]; print("@@LARAVEL_BLENDER_JSON@@" + json.dumps({"objects": len(bpy.data.objects), "args": args}))',
        ['--name' => 'cube'],
        $this->directory.'/cube.blend',
    )->run()->throw();

    expect($result->json())->toBe(['objects' => 3, 'args' => ['--name', 'cube']]);
});

it('reports python errors', function () {
    $result = Blender::python('raise ValueError("boom")')->run();

    expect($result->failed())->toBeTrue()
        ->and(implode("\n", $result->errors()))->toContain('ValueError: boom');
});

it('reports missing files', function () {
    expect(Blender::open($this->directory.'/missing.blend')->run()->failed())->toBeTrue();
});

it('opens files whose name looks like a blender option', function (string $name) {
    copy($this->directory.'/cube.blend', $this->directory.'/'.$name);

    $result = Blender::open($name)
        ->path($this->directory)
        ->pythonExpression('import bpy, json; print("@@LARAVEL_BLENDER_JSON@@" + json.dumps({"file": bpy.data.filepath, "objects": len(bpy.data.objects)}))')
        ->run()
        ->throw();

    // realpath() on both sides: on Windows Blender may report the 8.3 short name of the directory (RUNNER~1).
    expect(realpath($result->json('file')))->toBe(realpath($this->directory.DIRECTORY_SEPARATOR.$name))
        ->and($result->json('objects'))->toBe(3);
})->with(['-test.blend', '-y', '--python-expr']);

it('converts and inspects files whose name starts with a dash', function () {
    copy($this->directory.'/cube.blend', $this->directory.'/-cube.blend');

    $cwd = getcwd();
    chdir($this->directory);

    try {
        $output = Blender::convert('-cube.blend', '-cube.glb');
        $roundTrip = Blender::convert('-cube.glb', '-cube.obj');
        $info = Blender::inspect('-cube.obj');
    } finally {
        chdir($cwd);
    }

    expect($output)->toBeFile()
        ->and(realpath($output))->toBe(realpath($this->directory.DIRECTORY_SEPARATOR.'-cube.glb'))
        ->and($roundTrip)->toBeFile()
        ->and(collect($info['objects'])->where('type', 'MESH'))->not->toBeEmpty();
});

it('renders a frame', function () {
    $result = Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->output($this->directory.'/render/frame_####')
        ->format('PNG')
        ->pythonExpression('import bpy; s = bpy.context.scene; s.cycles.samples = 1; s.cycles.use_denoising = False; s.render.resolution_percentage = 5')
        ->cyclesDevice('CPU')
        ->run()
        ->throw();

    expect(slashes($result->savedFiles()))->toBe(slashes([$this->directory.'/render/frame_0001.png']), $result->output().PHP_EOL.$result->errorOutput())
        ->and($this->directory.'/render/frame_0001.png')->toBeFile();
});

it('reports the render progress and fires the events', function () {
    Event::fake();

    $reported = [];
    $saved = [];
    $output = '';

    $result = Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->cyclesDevice('CPU')
        ->output($this->directory.'/render/frame_####')
        ->format('PNG')
        ->resolution(32, 24)
        ->samples(8)
        ->denoise(false)
        ->animation(1, 2)
        ->onProgress(function (RenderProgress $progress) use (&$reported) {
            $reported[] = $progress;
        })
        ->onFrameSaved(function (string $path, RenderProgress $progress) use (&$saved) {
            $saved[$progress->frame] = $path;
        })
        ->run(function (string $type, string $buffer) use (&$output) {
            $output .= $buffer;
        })
        ->throw();

    $percents = array_map(fn (RenderProgress $progress) => $progress->percent, $reported);
    $sorted = $percents;
    sort($sorted);

    // On failure, show what Blender printed and what was parsed (log formats differ between Blender versions).
    $debug = json_encode(array_map(fn (RenderProgress $progress) => [$progress->frame, $progress->percent, $progress->samplesDone, $progress->samplesTotal, $progress->line], $reported)).PHP_EOL.$output;

    expect($percents)->toBe($sorted, $debug)
        ->and(end($percents))->toBe(100.0, $debug)
        ->and(collect($reported)->pluck('frame')->filter()->unique()->values()->all())->toBe([1, 2], $debug)
        ->and(collect($reported)->pluck('totalFrames')->unique()->all())->toBe([2], $debug)
        ->and(collect($reported)->contains(fn (RenderProgress $progress) => $progress->samplesTotal === 8 && $progress->samplesDone === 8))->toBeTrue($debug)
        ->and(slashes(array_values($saved)))->toBe(slashes($result->savedFiles()), $debug)
        ->and(array_keys($saved))->toBe([1, 2], $debug)
        ->and($output)->toMatch('/Fra:\s*2\b/');

    Event::assertDispatched(BlenderStarted::class);
    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => $event->result === $result
        && count($event->savedFiles) === 2
        && $event->duration > 0);
    Event::assertNotDispatched(BlenderFailed::class);
});

/**
 * Whether the pixel of a PNG image is fully transparent (null when GD is not available).
 */
function transparentPixel(string $path, int $x, int $y): ?bool
{
    if (! function_exists('imagecreatefrompng')) {
        return null;
    }

    return (imagecolorat(imagecreatefrompng($path), $x, $y) >> 24) === 127;
}

/**
 * The RGB color of a pixel of a PNG image, or null when GD is not available.
 *
 * @return array{0: int, 1: int, 2: int}|null
 */
function pixelColor(string $path, int $x, int $y): ?array
{
    if (! function_exists('imagecreatefrompng')) {
        return null;
    }

    $color = imagecolorat(imagecreatefrompng($path), $x, $y);

    return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
}

/**
 * The PNG color type: 2 for RGB, 6 for RGBA.
 */
function pngColorType(string $path): int
{
    return ord((string) file_get_contents($path, length: 26)[25]);
}

it('renders with fluent render settings', function () {
    $result = Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->cyclesDevice('CPU')
        ->output($this->directory.'/render/frame_####')
        ->format('PNG')
        ->resolution(80, 60, 50)
        ->samples(1)
        ->denoise(false)
        ->transparent()
        ->run()
        ->throw();

    $image = $this->directory.'/render/frame_0001.png';

    expect(slashes($result->savedFiles()))->toBe(slashes([$image]))
        ->and(array_slice(getimagesize($image), 0, 2))->toBe([40, 30])
        ->and(pngColorType($image))->toBe(6)
        ->and(transparentPixel($image, 0, 0))->not->toBeFalse();
});

it('renders a still image with the requested camera', function () {
    $output = $this->directory.'/stills/#cube.jpg';

    $result = Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->pythonExpression('import bpy; data = bpy.data.cameras.new("Top"); camera = bpy.data.objects.new("Top", data); camera.location = (0, 0, 10); bpy.context.scene.collection.objects.link(camera)')
        ->camera('Top')
        ->resolution(32, 24)
        ->samples(1)
        ->denoise()
        ->quality(70)
        ->renderStill($output)
        ->run()
        ->throw();

    expect(slashes($result->json('output')))->toBe(slashes($output))
        ->and(slashes($result->savedFiles()))->toBe(slashes([$output]))
        ->and(getimagesize($output))->toMatchArray([0 => 32, 1 => 24, 'mime' => 'image/jpeg']);
});

it('renders a video to an exact path', function (string $extension, string $codec, string $signature, int $offset) {
    $output = $this->directory."/videos/#cube.{$extension}";
    $progress = [];

    $result = Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->resolution(32, 24)
        ->samples(1)
        ->denoise(false)
        ->renderVideo($output, start: 1, end: 3, fps: 12)
        ->onProgress(function (RenderProgress $update) use (&$progress) {
            $progress[] = $update;
        })
        ->run()
        ->throw();

    expect(slashes($result->json('output')))->toBe(slashes($output))
        ->and(slashes($result->savedFiles()))->toBe(slashes([$output]))
        ->and($result->json())->toMatchArray([
            'frame_start' => 1,
            'frame_end' => 3,
            'frames' => 3,
            'fps' => 12,
            'codec' => $codec,
            'width' => 32,
            'height' => 24,
        ])
        ->and(file_get_contents($output, length: $offset + strlen($signature)))->toEndWith($signature)
        ->and(end($progress)->percent)->toBe(100.0, $result->output().$result->errorOutput())
        ->and(end($progress)->framesCompleted)->toBe(3);
})->with([
    'mp4' => ['mp4', 'H264', 'ftyp', 4],
    'webm' => ['webm', 'WEBM', "\x1A\x45\xDF\xA3", 0],
]);

it('renders with scene overrides', function () {
    $output = $this->directory.'/overrides/cube.png';

    Blender::render($this->directory.'/cube.blend')
        ->engine('CYCLES')
        ->pythonExpression('import bpy; bpy.data.materials.new("Paint")')
        ->withoutLights()
        ->addLight('SUN', location: [3, -3, 5], energy: 5)
        ->background([0, 0, 1])
        ->materialColor('Paint', [1, 0, 0])
        ->assignMaterial('Cube', 'Paint')
        ->resolution(32, 32)
        ->samples(4)
        ->denoise(false)
        ->renderStill($output)
        ->run()
        ->throw();

    $background = pixelColor($output, 0, 0) ?? [0, 0, 255];
    $cube = pixelColor($output, 16, 16) ?? [255, 0, 0];

    expect($background[2])->toBeGreaterThan(200)
        ->and($background[0])->toBeLessThan(50)
        ->and($cube[0])->toBeGreaterThan($cube[1] + 50)
        ->and($cube[0])->toBeGreaterThan($cube[2] + 50);
});

it('fails with a missing light or material', function (Closure $override, string $error) {
    $result = $override(Blender::render($this->directory.'/cube.blend'))->renderStill($this->directory.'/missing.png')->run();

    expect($result->failed())->toBeTrue()
        ->and(implode("\n", $result->errors()))->toContain($error);
})->with([
    'light' => [fn ($blender) => $blender->light('Missing', energy: 1), 'Light not found: Missing'],
    'material' => [fn ($blender) => $blender->materialColor('Missing', [1, 1, 1]), 'Material not found: Missing'],
    'object' => [fn ($blender) => $blender->assignMaterial('Missing', 'Material'), 'Object not found: Missing'],
    'environment' => [fn ($blender) => $blender->environment('missing.hdr'), 'Environment image not found'],
]);

it('fails to render with a missing camera', function () {
    $result = Blender::render($this->directory.'/cube.blend')->camera('Missing')->run();

    expect($result->failed())->toBeTrue()
        ->and(implode("\n", $result->errors()))->toContain('Camera not found: Missing');
});

it('renders thumbnails', function (string $format) {
    $model = Blender::convert($this->directory.'/cube.blend', $this->directory."/cube.{$format}");

    $thumbnail = Blender::thumbnail($model, $this->directory."/thumbs/{$format}.png", 64, ['samples' => 4]);

    expect(slashes($thumbnail))->toBe(slashes($this->directory."/thumbs/{$format}.png"))
        ->and(array_slice(getimagesize($thumbnail), 0, 2))->toBe([64, 64])
        ->and(pngColorType($thumbnail))->toBe(6)
        ->and(transparentPixel($thumbnail, 0, 0))->not->toBeFalse()
        ->and(transparentPixel($thumbnail, 32, 32))->not->toBeTrue();
})->with(['glb', 'obj', 'stl', 'blend']);

it('renders thumbnails from several points of view', function () {
    $progress = [];

    $views = [
        $this->directory.'/views/front.png' => ['azimuth' => 0, 'elevation' => 0],
        $this->directory.'/views/top.jpg' => ['elevation' => 90, 'margin' => 0.3],
        $this->directory.'/views/#side.webp' => ['azimuth' => 90],
    ];

    $pending = Blender::thumbnailingViews($this->directory.'/cube.blend', $views, 40, ['samples' => 2])
        ->onProgress(function (RenderProgress $update) use (&$progress) {
            $progress[] = $update;
        });
    $result = $pending->run()->throw();

    expect(slashes(array_column($result->json('outputs'), 'output')))->toBe(slashes(array_keys($views)))
        ->and(slashes($result->savedFiles()))->toBe(slashes(array_keys($views)))
        ->and(end($progress)->percent)->toBe(100.0);

    [$front, $top, $side] = array_keys($views);

    expect(getimagesize($front))->toMatchArray([0 => 40, 1 => 40, 'mime' => 'image/png'])
        ->and(pngColorType($front))->toBe(6)
        ->and(getimagesize($top))->toMatchArray([0 => 40, 1 => 40, 'mime' => 'image/jpeg'])
        ->and(getimagesize($side))->toMatchArray([0 => 40, 1 => 40, 'mime' => 'image/webp']);
});

it('renders thumbnails in other formats', function (string $extension, string $mime) {
    $thumbnail = Blender::thumbnail($this->directory.'/cube.blend', $this->directory."/thumbs/cube.{$extension}", 48, [
        'samples' => 2,
        'elevation' => 60,
        'azimuth' => -20,
    ]);

    expect(getimagesize($thumbnail))->toMatchArray([0 => 48, 1 => 48, 'mime' => $mime]);
})->with([
    ['jpg', 'image/jpeg'],
    ['webp', 'image/webp'],
]);
