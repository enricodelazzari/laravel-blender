<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\BlenderProcessFailed;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\InvalidConfiguration;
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

it('converts several files in a single process', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"conversions":[{"output":"/abs/chair.glb"},{"output":"/abs/table.stl"}]}')]);

    expect(Blender::convertMany(['/in/chair.fbx' => '/out/chair.glb', '/in/table.blend' => '/out/table.stl'], ['export_apply' => true], ['global_scale' => 2]))
        ->toBe(['/in/chair.fbx' => '/abs/chair.glb', '/in/table.blend' => '/abs/table.stl']);

    Process::assertRanTimes(fn () => true, 1);

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return in_array('--factory-startup', $command, true)
            && in_array(Blender::scriptsPath('convert.py'), $command, true)
            && ! in_array('/in/table.blend', $command, true)
            && array_slice($command, array_search('--', $command, true)) === [
                '--',
                '--batch=[{"input":"/in/chair.fbx","output":"/out/chair.glb"},{"input":"/in/table.blend","output":"/out/table.stl"}]',
                '--export-options={"export_apply":true}',
                '--import-options={"global_scale":2}',
            ];
    });
});

it('falls back to the requested output paths of the conversions', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"conversions":[]}')]);

    expect(Blender::convertMany(['-chair.fbx' => '-chair.glb']))->toBe(['-chair.fbx' => '-chair.glb']);
});

it('validates the conversions', function (array $files, string $exception) {
    expect(fn () => Blender::conversions($files))->toThrow($exception);
})->with([
    'no files' => [[], InvalidArgumentException::class],
    'list of files' => [['/in/chair.fbx'], InvalidArgumentException::class],
    'output not a string' => [['/in/chair.fbx' => ['/out/chair.glb']], InvalidArgumentException::class],
    'unsupported input' => [['/in/chair.psd' => '/out/chair.glb'], UnsupportedFormat::class],
    'unsupported output' => [['/in/chair.fbx' => '/out/chair.wrl'], UnsupportedFormat::class],
    'nul byte' => [["/in/chair\0.fbx" => '/out/chair.glb'], InvalidArgument::class],
    'same output' => [['/in/a.fbx' => '/out/model.glb', '/in/b.obj' => '/out/model.glb'], InvalidArgumentException::class],
]);

it('fails the conversion of several files when one fails', function () {
    Process::fake(['*' => Process::result(
        "Error: Unable to convert /in/b.obj: File not found: /in/b.obj\n@@LARAVEL_BLENDER_JSON@@{\"conversions\":[]}",
        'RuntimeError: 1 of 2 conversions failed',
        1,
    )]);

    Blender::convertMany(['/in/a.fbx' => '/out/a.glb', '/in/b.obj' => '/out/b.glb']);
})->throws(BlenderProcessFailed::class);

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

it('renders thumbnails of imported files', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"output":"/out/chair.png"}')]);

    expect(Blender::thumbnail('/in/chair.fbx', '/out/chair.png', 256, ['elevation' => 40, 'samples' => 8]))->toBe('/out/chair.png');

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return in_array('--factory-startup', $command, true)
            && in_array(Blender::scriptsPath('thumbnail.py'), $command, true)
            && array_slice($command, array_search('--', $command, true)) === [
                '--', '--input=/in/chair.fbx', '--size=256',
                '--options={"elevation":40,"azimuth":35,"margin":0.08,"lens":50,"engine":"CYCLES","lights":"auto","world_color":null,"import_options":[]}',
            ]
            && generatedStep($command, 'apply_render_settings') === ['resolution' => [256, 256, 100], 'samples' => 8, 'transparent' => true, 'scene' => null]
            && generatedStep($command, 'render_still') === ['path' => '/out/chair.png', 'scene_name' => null];
    });
});

it('renders thumbnails of blend files by opening them', function () {
    $command = Blender::thumbnailing('/in/scene.blend', '/out/scene.jpg', options: ['quality' => 80, 'denoise' => true])->toArray();

    expect($command)->toContain('/in/scene.blend')
        ->not->toContain('--input')
        ->and(generatedStep($command, 'apply_render_settings'))->toBe([
            'resolution' => [512, 512, 100], 'samples' => 16, 'transparent' => false, 'denoise' => true, 'quality' => 80, 'scene' => null,
        ]);
});

it('lets fluent render settings override the thumbnail defaults', function () {
    $command = Blender::thumbnailing('/in/chair.glb', '/out/chair.webp')->samples(64)->transparent(false)->toArray();

    expect(generatedStep($command, 'apply_render_settings'))->toMatchArray(['samples' => 64, 'transparent' => false]);
});

it('rejects unsupported thumbnail formats', function (string $input, string $output) {
    Blender::thumbnailing($input, $output);
})->with([
    ['model.psd', 'model.png'],
    ['model.glb', 'model.gif'],
])->throws(UnsupportedFormat::class);

it('rejects unknown thumbnail options', function () {
    Blender::thumbnailing('model.glb', 'model.png', options: ['angle' => 10]);
})->throws(InvalidArgumentException::class, 'Unknown thumbnail options [angle]');

it('renders thumbnails from several points of view in a single process', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"outputs":[{"output":"/abs/front.png"},{"output":"/abs/top.jpg"}]}')]);

    expect(Blender::thumbnails('/in/chair.glb', [
        '/out/front.png' => ['azimuth' => 0, 'elevation' => 10],
        '/out/top.jpg' => ['elevation' => 90, 'lens' => 35, 'margin' => 0.2],
    ], 256, ['azimuth' => 20, 'samples' => 8]))->toBe(['/abs/front.png', '/abs/top.jpg']);

    Process::assertRanTimes(fn () => true, 1);

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;
        $options = json_decode((string) Str::after(collect($command)->first(fn ($argument) => str_starts_with($argument, '--options=')), '--options='), true);

        return in_array(Blender::scriptsPath('thumbnail.py'), $command, true)
            && $options['azimuth'] == 0 && $options['elevation'] == 10
            && generatedStep($command, 'render_still') === null
            && ! array_key_exists('transparent', generatedStep($command, 'apply_render_settings'))
            && generatedStep($command, 'render_views') == [
                'views' => [
                    ['path' => '/out/front.png', 'elevation' => 10, 'azimuth' => 0, 'margin' => 0.08, 'lens' => 50, 'transparent' => true],
                    ['path' => '/out/top.jpg', 'elevation' => 90, 'azimuth' => 20, 'margin' => 0.2, 'lens' => 35, 'transparent' => false],
                ],
                'scene_name' => null,
            ];
    });
});

it('falls back to the requested paths of the views', function () {
    Process::fake(['*' => Process::result('@@LARAVEL_BLENDER_JSON@@{"scene":"Scene"}')]);

    expect(Blender::thumbnails('/in/scene.blend', ['/out/a.png' => [], '/out/b.webp' => ['transparent' => false]]))->toBe(['/out/a.png', '/out/b.webp']);
});

it('applies the transparent option to every view', function () {
    $command = Blender::thumbnailingViews('/in/chair.glb', ['/out/a.png' => [], '/out/b.png' => ['transparent' => true]], options: ['transparent' => false])->toArray();

    expect(array_column(generatedStep($command, 'render_views')['views'], 'transparent'))->toBe([false, true])
        ->and(generatedStep($command, 'apply_render_settings')['transparent'])->toBeFalse();
});

it('validates the thumbnail views', function (array $views, string $exception) {
    expect(fn () => Blender::thumbnailingViews('/in/chair.glb', $views))->toThrow($exception);
})->with([
    'no views' => [[], InvalidArgumentException::class],
    'list of views' => [[['azimuth' => 0]], InvalidArgumentException::class],
    'not an array' => [['/out/a.png' => 10], InvalidArgumentException::class],
    'unknown option' => [['/out/a.png' => ['angle' => 10]], InvalidArgumentException::class],
    'unsupported format' => [['/out/a.gif' => []], UnsupportedFormat::class],
    'invalid number' => [['/out/a.png' => ['azimuth' => 'left']], InvalidConfiguration::class],
    'invalid lens' => [['/out/a.png' => ['lens' => 0]], InvalidArgumentException::class],
    'nul byte' => [["/out/a\0.png" => []], InvalidArgument::class],
]);

it('installs the package', function () {
    Process::fake(['*' => Process::result('Blender 4.2.3')]);

    $config = config_path('blender.php');

    if (file_exists($config)) {
        unlink($config);
    }

    $this->artisan('blender:install')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->expectsOutputToContain('4.2.3')
        ->assertSuccessful();

    expect($config)->toBeFile();

    unlink($config);
});
