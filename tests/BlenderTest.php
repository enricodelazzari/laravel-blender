<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\UnsupportedFormat;
use Maize\Blender\Facades\Blender;

beforeEach(fn () => config()->set('blender.binary', 'blender'));

it('detects the version', function () {
    Process::fake(['*' => Process::result("Blender 4.2.3 LTS\n\tbuild date: 2024-10-15\n")]);

    expect(Blender::version())->toBe('4.2.3')
        ->and(Blender::available())->toBeTrue();
});

it('reports a missing binary', function () {
    Process::fake(['*' => Process::result(errorOutput: 'blender: command not found', exitCode: 127)]);

    expect(Blender::available())->toBeFalse();

    Blender::version();
})->throws(BlenderException::class, 'command not found');

it('converts other formats on an empty scene', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"output":"/out/model.glb"}')]);

    expect(Blender::convert('/in/model.fbx', '/out/model.glb', ['export_draco_mesh_compression_enable' => true]))
        ->toBe('/out/model.glb');

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return in_array('--factory-startup', $command, true)
            && in_array(Blender::scriptsPath('convert.py'), $command, true)
            && array_slice($command, array_search('--', $command, true)) === [
                '--', '--output=/out/model.glb', '--export-options={"export_draco_mesh_compression_enable":true}', '--input=/in/model.fbx',
            ];
    });
});

it('passes paths starting with a dash unambiguously', function () {
    expect(Blender::conversion('-model.fbx', '-model.glb')->toArray())
        ->toContain('--output=-model.glb', '--input=-model.fbx')
        ->not->toContain('-model.fbx', '-model.glb');

    $command = Blender::conversion('-scene.blend', '-scene.obj')->toArray();

    expect($command)->toContain('.'.DIRECTORY_SEPARATOR.'-scene.blend', '--output=-scene.obj')
        ->not->toContain('-scene.blend');
});

it('inspects other formats passing the path unambiguously', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"scenes":[]}')]);

    Blender::inspect('-model.fbx');

    Process::assertRan(fn (PendingProcess $process) => array_slice($process->command, -2) === ['--', '--input=-model.fbx']);
});

it('rejects paths containing NUL bytes', function (Closure $callback) {
    Process::fake();

    $callback();

    Process::assertNothingRan();
})->with([
    'conversion input' => [fn () => Blender::conversion("/in/model.fbx\0.sh", '/out/model.glb')],
    'conversion output' => [fn () => Blender::conversion('/in/model.fbx', "/out/model\0.glb")],
    'inspect' => [fn () => Blender::inspect("/in/scene\0.blend")],
])->throws(InvalidArgument::class, 'contains a NUL byte');

it('converts blend files by opening them', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"output":"/out/scene.obj"}')]);

    Blender::convert('/in/scene.blend', '/out/scene.obj');

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return in_array('/in/scene.blend', $command, true)
            && ! in_array('--input', $command, true);
    });
});

it('rejects unsupported formats', function (string $input, string $output) {
    Blender::conversion($input, $output);
})->with([
    ['model.psd', 'model.glb'],
    ['model.fbx', 'model.wrl'],
    ['model', 'model.glb'],
])->throws(UnsupportedFormat::class);

it('inspects a file', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"scenes":[{"name":"Scene"}]}')]);

    expect(Blender::inspect('/in/scene.blend'))->toBe(['scenes' => [['name' => 'Scene']]]);
});

it('exposes the bundled scripts', function () {
    expect(Blender::scriptsPath('convert.py'))->toBeFile()
        ->and(Blender::scriptsPath('inspect.py'))->toBeFile()
        ->and(Blender::scriptsPath('laravel_blender.py'))->toBeFile();
});

it('shows the installation info', function () {
    Process::fake(['*' => Process::result('Blender 4.2.3')]);

    $this->artisan('blender:info')
        ->expectsOutputToContain('4.2.3')
        ->assertSuccessful();
});

it('fails the info command when blender is missing', function () {
    Process::fake(['*' => Process::result(exitCode: 127)]);

    $this->artisan('blender:info')->assertFailed();
});
