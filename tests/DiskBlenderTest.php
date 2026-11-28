<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Maize\Blender\Exceptions\BlenderProcessFailed;
use Maize\Blender\Exceptions\FileNotFoundOnDisk;
use Maize\Blender\Facades\Blender;
use Maize\Blender\Storage\DiskResult;
use Maize\Blender\Storage\Workspace;

beforeEach(function () {
    config()->set('blender.binary', 'blender');
    config()->set('blender.temporary_directory', $this->temporary = temporaryDirectory());

    $this->models = Storage::fake('models');
    $this->exports = Storage::fake('exports');
});

afterEach(function () {
    expect(glob($this->temporary.'/*'))->toBe([]);
});

function localPath(string $path): string
{
    return str_replace('/', DIRECTORY_SEPARATOR, $path);
}

/**
 * The value of the given option in a faked command, in both the `--option value` and `--option=value` forms.
 */
function argument(PendingProcess $process, string $option): string
{
    foreach ($process->command as $position => $argument) {
        if (str_starts_with($argument, $option.'=')) {
            return substr($argument, strlen($option) + 1);
        }

        if ($argument === $option) {
            return $process->command[$position + 1];
        }
    }

    throw new RuntimeException("Missing argument [{$option}].");
}

it('converts a file of a disk to another disk', function () {
    $this->models->put('chairs/chair.fbx', 'fbx');

    Process::fake(function (PendingProcess $process) {
        $input = argument($process, '--input');
        $output = argument($process, '--output');

        expect($input)->toStartWith($this->temporary)->toEndWith(localPath('/input/chairs/chair.fbx'))
            ->and(file_get_contents($input))->toBe('fbx')
            ->and($output)->toStartWith($this->temporary)->toEndWith(localPath('/output/exports/chair.glb'));

        file_put_contents($output, 'glb');

        return Process::result('@@LARAVEL_BLENDER_JSON@@'.json_encode(['output' => $output]));
    });

    $path = Blender::fromDisk('models')->toDisk('exports')->convert('chairs/chair.fbx', 'exports/chair.glb');

    expect($path)->toBe('exports/chair.glb');

    $this->exports->assertExists('exports/chair.glb');
    expect($this->exports->get('exports/chair.glb'))->toBe('glb');
    $this->models->assertMissing('exports/chair.glb');
});

it('converts several files of a disk to another disk in a single process', function () {
    $this->models->put('chairs/chair.fbx', 'fbx');
    $this->models->put('table.obj', 'obj');

    Process::fake(function (PendingProcess $process) {
        $batch = json_decode(argument($process, '--batch'), true);

        expect($batch)->toHaveCount(2)
            ->and($batch[0]['input'])->toStartWith($this->temporary)->toEndWith(localPath('/input/chairs/chair.fbx'))
            ->and(file_get_contents($batch[1]['input']))->toBe('obj')
            ->and($batch[1]['output'])->toStartWith($this->temporary)->toEndWith(localPath('/output/exports/table.glb'));

        foreach ($batch as $conversion) {
            file_put_contents($conversion['output'], 'glb');
        }

        return Process::result('@@LARAVEL_BLENDER_JSON@@'.json_encode(['conversions' => $batch]));
    });

    $paths = Blender::fromDisk('models')->toDisk('exports')->convertMany([
        'chairs/chair.fbx' => 'exports/chair.glb',
        'table.obj' => '/exports/table.glb',
    ]);

    expect($paths)->toBe(['chairs/chair.fbx' => 'exports/chair.glb', 'table.obj' => 'exports/table.glb']);

    Process::assertRanTimes(fn () => true, 1);
    $this->exports->assertExists(['exports/chair.glb', 'exports/table.glb']);
});

it('uploads every file written by a gltf export', function () {
    $this->models->put('chair.blend', 'blend');

    Process::fake(function (PendingProcess $process) {
        $output = argument($process, '--output');
        $directory = dirname($output);

        file_put_contents($output, '{}');
        file_put_contents($directory.'/chair.bin', 'bin');
        mkdir($directory.'/textures');
        file_put_contents($directory.'/textures/wood.png', 'png');

        return Process::result('@@LARAVEL_BLENDER_JSON@@'.json_encode(['output' => $output]));
    });

    Blender::disk('models')->convert('chair.blend', '/web/chair.gltf');

    $this->models->assertExists(['web/chair.gltf', 'web/chair.bin', 'web/textures/wood.png', 'chair.blend']);
    expect($this->models->allFiles('web'))->toHaveCount(3);
});

it('downloads extra files keeping their relative structure', function () {
    $this->models->put('scenes/room.blend', 'blend');
    $this->models->put('scenes/textures/wood.png', 'wood');
    $this->models->put('scenes/textures/metal.png', 'metal');
    $this->models->put('shared/hdri.exr', 'hdri');

    Process::fake(function (PendingProcess $process) {
        $file = collect($process->command)->first(fn (string $argument) => str_ends_with($argument, 'room.blend'));
        $root = dirname($file, 2);

        expect(file_get_contents(dirname($file).'/textures/wood.png'))->toBe('wood')
            ->and(file_get_contents(dirname($file).'/textures/metal.png'))->toBe('metal')
            ->and(file_get_contents($root.'/shared/hdri.exr'))->toBe('hdri');

        return Process::result('@@LARAVEL_BLENDER_JSON@@'.json_encode(['file' => $file, 'objects' => []]));
    });

    $info = Blender::disk('models')
        ->with(['scenes/textures/'])
        ->with('shared/hdri.exr')
        ->inspect('scenes/room.blend');

    expect($info)->toBe(['file' => 'scenes/room.blend', 'objects' => []]);
});

it('throws when the input does not exist on the disk', function () {
    Process::fake();

    try {
        Blender::disk('models')->convert('missing.fbx', 'missing.glb');
    } finally {
        Process::assertNothingRan();
    }
})->throws(FileNotFoundOnDisk::class, 'The file [missing.fbx] does not exist on the [models] disk.');

it('throws when an extra file does not exist on the disk', function () {
    $this->models->put('room.blend', 'blend');

    Blender::disk('models')->with('textures/wood.png')->inspect('room.blend');
})->throws(FileNotFoundOnDisk::class, 'textures/wood.png');

it('refuses paths escaping the working directory', function () {
    Blender::disk('models')->inspect('../etc/passwd.obj');
})->throws(InvalidArgumentException::class);

it('cleans up and uploads nothing when blender fails', function () {
    $this->models->put('chair.fbx', 'fbx');

    Process::fake(function (PendingProcess $process) {
        file_put_contents(argument($process, '--output'), 'partial');

        return Process::result(errorOutput: 'Error: boom', exitCode: 1);
    });

    expect(fn () => Blender::fromDisk('models')->toDisk('exports')->convert('chair.fbx', 'chair.glb'))
        ->toThrow(BlenderProcessFailed::class);

    expect($this->exports->allFiles())->toBe([]);
});

it('renders a file of a disk and uploads the saved frames', function () {
    $this->models->put('scenes/product.blend', 'blend');

    Process::fake(function (PendingProcess $process) {
        $output = argument($process, '--render-output');

        expect($output)->toEndWith(localPath('/output/renders/product_####'))
            ->and(in_array('CYCLES', $process->command, true))->toBeTrue();

        $saved = [];

        foreach ([1, 2] as $frame) {
            $file = str_replace('####', sprintf('%04d', $frame), $output).'.png';
            file_put_contents($file, "frame {$frame}");
            $saved[] = "Saved: '{$file}'";
        }

        return Process::result(implode("\n", $saved));
    });

    $result = Blender::fromDisk('models')
        ->toDisk('exports')
        ->render('scenes/product.blend')
        ->engine('CYCLES')
        ->when(true, fn ($render) => $render->output('renders/product_####'))
        ->frame('1..2')
        ->run()
        ->throw();

    expect($result)->toBeInstanceOf(DiskResult::class)
        ->and($result->successful())->toBeTrue()
        ->and($result->savedFiles())->toBe(['renders/product_0001.png', 'renders/product_0002.png'])
        ->and($result->disk())->toBe($this->exports)
        ->and($this->exports->get('renders/product_0002.png'))->toBe('frame 2');
});

it('renders next to the input file by default', function () {
    $this->models->put('scenes/product.blend', 'blend');

    Process::fake(function (PendingProcess $process) {
        $file = str_replace('####', '0001', argument($process, '--render-output')).'.png';
        file_put_contents($file, 'png');

        return Process::result("Saved: '{$file}'");
    });

    expect(Blender::disk('models')->render('scenes/product.blend')->run()->savedFiles())
        ->toBe(['scenes/product_0001.png']);

    $this->models->assertExists('scenes/product_0001.png');
});

it('runs custom operations in a workspace', function () {
    $this->models->put('chair.glb', 'glb');

    $path = Blender::disk('models')->process('chair.glb', function (Workspace $workspace) {
        expect(file_get_contents($workspace->input('chair.glb')))->toBe('glb');

        file_put_contents($workspace->output('thumbs/chair.png'), 'png');

        return 'thumbs/chair.png';
    });

    expect($path)->toBe('thumbs/chair.png');
    $this->models->assertExists('thumbs/chair.png');
});

it('uses a configurable temporary directory', function () {
    config()->set('blender.temporary_directory', null);

    expect(app(Maize\Blender\Blender::class)->temporaryDirectory())->toBe(sys_get_temp_dir());

    config()->set('blender.temporary_directory', '/data/tmp');

    expect(app(Maize\Blender\Blender::class)->temporaryDirectory())->toBe('/data/tmp');
});

it('accepts filesystem instances', function () {
    $this->models->put('chair.fbx', 'fbx');

    Process::fake(function (PendingProcess $process) {
        file_put_contents(argument($process, '--output'), 'obj');

        return Process::result('@@LARAVEL_BLENDER_JSON@@{}');
    });

    Blender::disk($this->models)->toDisk($this->exports)->convert('chair.fbx', 'chair.obj');

    $this->exports->assertExists('chair.obj');
});
