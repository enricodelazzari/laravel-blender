<?php

declare(strict_types=1);

use Maize\Blender\Facades\Blender;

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

    expect($result->json('file'))->toBe(realpath($this->directory).DIRECTORY_SEPARATOR.$name)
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

    expect($output)->toBe(realpath($this->directory).DIRECTORY_SEPARATOR.'-cube.glb')->toBeFile()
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

    expect($result->savedFiles())->toBe([$this->directory.'/render/frame_0001.png'], $result->output().PHP_EOL.$result->errorOutput())
        ->and($this->directory.'/render/frame_0001.png')->toBeFile();
});
