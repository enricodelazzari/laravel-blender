<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Maize\Blender\Facades\Blender;

/*
 * These tests run the real Blender binary on files stored on (fake) disks
 * and are skipped when Blender is not installed.
 */

beforeEach(function () {
    config()->set('blender.timeout', 120);
    config()->set('blender.temporary_directory', $this->temporary = temporaryDirectory());

    requiresBlender();

    $this->models = Storage::fake('models');
    $this->exports = Storage::fake('exports');

    $directory = temporaryDirectory();

    Blender::python(sprintf(
        'import bpy; bpy.ops.wm.save_as_mainfile(filepath=%s)',
        json_encode($directory.'/cube.blend', JSON_UNESCAPED_SLASHES),
    ))->factoryStartup()->run()->throw();

    $this->models->writeStream('scenes/cube.blend', fopen($directory.'/cube.blend', 'rb'));
});

afterEach(function () {
    expect(glob($this->temporary.'/*'))->toBe([]);
});

it('converts, inspects and renders files stored on disks', function () {
    $disks = Blender::fromDisk('models')->toDisk('exports');

    expect($disks->convert('scenes/cube.blend', 'exports/cube.glb'))->toBe('exports/cube.glb');

    $this->exports->assertExists('exports/cube.glb');

    $info = Blender::disk('exports')->inspect('exports/cube.glb');

    expect($info['file'])->toBe('exports/cube.glb')
        ->and(collect($info['objects'])->firstWhere('name', 'Cube')['type'])->toBe('MESH');

    $result = $disks->render('scenes/cube.blend')
        ->engine('CYCLES')
        ->cyclesDevice('CPU')
        ->output('renders/cube_####')
        ->format('PNG')
        ->pythonExpression('import bpy; s = bpy.context.scene; s.cycles.samples = 1; s.cycles.use_denoising = False; s.render.resolution_percentage = 5')
        ->run()
        ->throw();

    expect($result->savedFiles())->toBe(['renders/cube_0001.png']);

    $this->exports->assertExists('renders/cube_0001.png');
    expect(substr((string) $this->exports->get('renders/cube_0001.png'), 1, 3))->toBe('PNG');
});

it('uploads every file of a separate gltf export', function () {
    Blender::disk('models')->convert('scenes/cube.blend', 'web/cube.gltf');

    $this->models->assertExists(['web/cube.gltf', 'web/cube.bin']);

    $info = Blender::disk('models')->with('web/cube.bin')->inspect('web/cube.gltf');

    expect(collect($info['objects'])->where('type', 'MESH'))->not->toBeEmpty();
});

it('renders thumbnails of files stored on disks', function () {
    $path = Blender::fromDisk('models')
        ->toDisk('exports')
        ->thumbnail('scenes/cube.blend', 'thumbs/cube.png', 32, ['samples' => 1]);

    expect($path)->toBe('thumbs/cube.png');

    $this->exports->assertExists('thumbs/cube.png');

    [$width, $height] = getimagesizefromstring((string) $this->exports->get('thumbs/cube.png'));

    expect([$width, $height])->toBe([32, 32]);
});
