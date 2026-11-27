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
