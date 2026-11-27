<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Maize\Blender\Enums\Engine;
use Maize\Blender\Enums\OutputFormat;
use Maize\Blender\Facades\Blender;
use Maize\Blender\PendingBlender;

beforeEach(function () {
    config()->set('blender.binary', '/opt/blender/blender');
    config()->set('blender.factory_startup', false);
    config()->set('blender.threads', null);
});

it('builds a safe default command', function () {
    expect(Blender::make()->toArray())->toBe([
        '/opt/blender/blender', '--background', '--disable-autoexec', '-noaudio',
    ]);
});

it('applies the configuration', function () {
    config()->set('blender.factory_startup', true);
    config()->set('blender.allow_autoexec', true);
    config()->set('blender.threads', 4);

    expect(Blender::make()->toArray())->toBe([
        '/opt/blender/blender', '--background', '--factory-startup', '--enable-autoexec', '-noaudio', '--threads', '4',
    ]);
});

it('emits the render arguments in the order blender expects', function () {
    $command = Blender::make()
        ->frame(1, 5)
        ->withArguments(['--cycles-device', 'CUDA'])
        ->python('/scripts/setup.py')
        ->output('/renders/frame_####')
        ->format(OutputFormat::Png)
        ->engine(Engine::Cycles)
        ->scene('Main')
        ->open('/files/scene.blend')
        ->threads(8)
        ->toArray();

    expect($command)->toBe([
        '/opt/blender/blender', '--background', '--disable-autoexec', '-noaudio',
        '/files/scene.blend',
        '--scene', 'Main',
        '--engine', 'CYCLES',
        '--render-output', '/renders/frame_####',
        '--render-format', 'PNG',
        '--threads', '8',
        '--python-exit-code', '1',
        '--python', '/scripts/setup.py',
        '--render-frame', '1,5',
        '--', '--cycles-device', 'CUDA',
    ]);
});

it('renders animations', function () {
    expect(Blender::open('a.blend')->animation(10, 20, 2)->toArray())
        ->toContain('--frame-start', '--frame-end', '--frame-jump', '--render-anim')
        ->and(array_slice(Blender::open('a.blend')->animation(10, 20, 2)->toArray(), -7))
        ->toBe(['--frame-start', '10', '--frame-end', '20', '--frame-jump', '2', '--render-anim']);
});

it('renders the start frame by default', function () {
    expect(Blender::render('a.blend')->toArray())->toContain('--render-frame', '+0');
});

it('accepts string engines, formats and cycles devices', function () {
    $command = Blender::make()->engine('BLENDER_EEVEE_NEXT')->format('jpeg')->cyclesDevice('optix+cpu')->toArray();

    expect($command)
        ->toContain('BLENDER_EEVEE_NEXT', 'JPEG')
        ->and(array_slice($command, -3))->toBe(['--', '--cycles-device', 'OPTIX+CPU']);
});

it('normalizes script arguments', function () {
    $command = Blender::python('print(1)', ['--width' => 100, '--flag' => true, '--empty' => null, 'positional'])->toArray();

    expect(array_slice($command, array_search('--', $command, true)))->toBe([
        '--', '--width', '100', '--flag', 'true', '--empty', 'positional',
    ]);
});

it('can disable the python exit code', function () {
    expect(Blender::python('print(1)')->pythonExitCode(false)->toArray())->not->toContain('--python-exit-code');
});

it('escapes the command for the shell', function () {
    expect(Blender::open('/my files/scene.blend')->toCommand())
        ->toBe('/opt/blender/blender --background --disable-autoexec -noaudio '.escapeshellarg('/my files/scene.blend'));
});

it('runs the process with timeout, environment and working directory', function () {
    Process::fake();

    Blender::open('scene.blend')
        ->timeout(30)
        ->env(['OCIO' => '/config.ocio'])
        ->path('/projects')
        ->run();

    Process::assertRan(function (PendingProcess $process) {
        return $process->command === ['/opt/blender/blender', '--background', '--disable-autoexec', '-noaudio', 'scene.blend']
            && $process->timeout === 30
            && $process->environment['OCIO'] === '/config.ocio'
            && is_dir($process->environment['LARAVEL_BLENDER_SCRIPTS'])
            && $process->path === '/projects';
    });
});

it('can run without timeout', function () {
    Process::fake();

    Blender::make()->forever()->run();

    Process::assertRan(fn (PendingProcess $process) => $process->timeout === null);
});

it('lets you customize the underlying process', function () {
    Process::fake();

    Blender::make()->tapProcess(fn (PendingProcess $process) => $process->idleTimeout(5))->run();

    Process::assertRan(fn (PendingProcess $process) => $process->idleTimeout === 5);
});

it('is macroable and conditionable', function () {
    PendingBlender::macro('preview', fn () => $this->format('JPEG')->engine(Engine::Workbench));

    $command = Blender::make()->when(true, fn ($blender) => $blender->preview())->toArray();

    expect($command)->toContain('JPEG', 'BLENDER_WORKBENCH');
});

it('applies render settings in a generated python step', function () {
    $command = Blender::render('/files/scene.blend')
        ->resolution(800, 600, 50)
        ->samples(32)
        ->camera('Front')
        ->transparent()
        ->denoise(false)
        ->quality(90)
        ->viewTransform('Standard', 'None')
        ->toArray();

    expect(generatedStep($command, 'apply_render_settings'))->toBe([
        'resolution' => [800, 600, 50],
        'samples' => 32,
        'camera' => 'Front',
        'transparent' => true,
        'denoise' => false,
        'quality' => 90,
        'view_transform' => 'Standard',
        'look' => 'None',
        'scene' => null,
    ]);
});

it('runs the render settings after the scripts and before rendering', function () {
    $command = Blender::render('/files/scene.blend')
        ->samples(4)
        ->scene('Studio')
        ->pythonExpression('print(1)')
        ->withOptions('--log-level')
        ->toArray();

    $settings = array_key_last(array_filter($command, fn (string $argument) => str_contains($argument, 'apply_render_settings')));

    expect($command[$settings - 1])->toBe('--python-expr')
        ->and(array_search('print(1)', $command, true))->toBeLessThan($settings)
        ->and(array_search('--log-level', $command, true))->toBeGreaterThan($settings)
        ->and(array_search('--render-frame', $command, true))->toBeGreaterThan($settings)
        ->and(array_slice($command, 4, 6))->toBe(['/files/scene.blend', '--scene', 'Studio', '--python-exit-code', '1', '--python-expr'])
        ->and(generatedStep($command, 'apply_render_settings'))->toBe(['samples' => 4, 'scene' => 'Studio']);
});

it('never interpolates setting values into python code', function () {
    $camera = 'Cam"); import os; os.system("rm -rf /"); ("';

    $step = collect(Blender::render('a.blend')->camera($camera)->toArray())
        ->first(fn (string $argument) => str_contains($argument, 'apply_render_settings'));

    expect($step)->not->toContain('os.system')
        ->and(generatedStep([$step], 'apply_render_settings')['camera'])->toBe($camera);
});

it('does not add a settings step without settings', function () {
    expect(generatedStep(Blender::render('a.blend')->toArray(), 'apply_render_settings'))->toBeNull()
        ->and(Blender::render('a.blend')->renderSettings())->toBe([])
        ->and(Blender::render('a.blend')->samples(2)->renderSettings())->toBe(['samples' => 2]);
});

it('validates render settings', function () {
    $blender = Blender::make();

    expect(fn () => $blender->resolution(0, 100))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->resolution(100, 100, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->samples(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->camera(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->quality(101))->toThrow(InvalidArgumentException::class)
        ->and($blender->renderSettings())->toBe([]);
});

it('renders a still image to an exact path', function () {
    $command = Blender::render('/files/scene.blend')->scene('Studio')->renderStill('/renders/#1.png')->toArray();

    expect($command)->not->toContain('--render-frame')
        ->and($command[count($command) - 2])->toBe('--python-expr')
        ->and(generatedStep($command, 'render_still'))->toBe(['path' => '/renders/#1.png', 'scene_name' => 'Studio'])
        ->and(Blender::render('a.blend')->renderStill('a.png')->frame(2)->toArray())->toContain('--render-frame')
        ->and(generatedStep(Blender::render('a.blend')->renderStill('a.png')->animation()->toArray(), 'render_still'))->toBeNull();
});

it('adds the python exit code for generated steps', function () {
    expect(Blender::open('a.blend')->samples(1)->toArray())->toContain('--python-exit-code')
        ->and(Blender::open('a.blend')->renderStill('a.png')->toArray())->toContain('--python-exit-code');
});
