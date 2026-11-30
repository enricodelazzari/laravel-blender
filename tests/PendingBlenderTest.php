<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Maize\Blender\Enums\Engine;
use Maize\Blender\Enums\LightType;
use Maize\Blender\Enums\OutputFormat;
use Maize\Blender\Enums\VideoCodec;
use Maize\Blender\Enums\VideoQuality;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\UnsupportedFormat;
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
    $command = Blender::open('a.blend')->animation(10, 20, 2)->toArray();

    expect($command)
        ->toContain('--frame-start', '--frame-end', '--frame-jump', '--render-anim')
        ->and(array_slice($command, -7))
        ->toBe(['--frame-start', '10', '--frame-end', '20', '--frame-jump', '2', '--render-anim']);
});

it('renders the start frame by default', function () {
    expect(Blender::render('a.blend')->toArray())->toContain('--render-frame', '+0');
});

it('accepts string engines, formats and cycles devices', function () {
    $command = Blender::make()->usingVersion('4.2.0')->engine('BLENDER_EEVEE_NEXT')->format('jpeg')->cyclesDevice('optix+cpu')->toArray();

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
            && $process->environment['PWD'] === '/projects'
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

it('renders a video to an exact path', function () {
    $command = Blender::render('/files/scene.blend')
        ->scene('Studio')
        ->samples(4)
        ->renderVideo('/renders/clip.MP4', start: 1, end: 48, step: 2, fps: 30, codec: VideoCodec::H264, quality: VideoQuality::High)
        ->toArray();

    expect($command)->not->toContain('--render-frame')
        ->and($command)->not->toContain('--render-anim')
        ->and($command[count($command) - 2])->toBe('--python-expr')
        ->and(generatedStep($command, 'apply_render_settings'))->not->toBeNull()
        ->and(generatedStep($command, 'render_video'))->toBe([
            'path' => '/renders/clip.MP4',
            'codec' => 'H264',
            'fps' => 30,
            'quality' => 'HIGH',
            'start' => 1,
            'end' => 48,
            'step' => 2,
            'scene_name' => 'Studio',
        ]);
});

it('keeps the scene settings of a video by default', function () {
    expect(generatedStep(Blender::render('a.blend')->renderVideo('a.webm', codec: 'av1', quality: 'lossless')->toArray(), 'render_video'))->toBe([
        'path' => 'a.webm',
        'codec' => 'AV1',
        'fps' => null,
        'quality' => 'LOSSLESS',
        'start' => null,
        'end' => null,
        'step' => null,
        'scene_name' => null,
    ])->and(generatedStep(Blender::render('a.blend')->renderVideo('a.mkv')->toArray(), 'render_video'))->toMatchArray([
        'codec' => null,
        'quality' => null,
    ]);
});

it('replaces the other render actions with a video', function () {
    expect(generatedStep(Blender::render('a.blend')->renderStill('a.png')->renderVideo('a.mp4')->toArray(), 'render_still'))->toBeNull()
        ->and(Blender::render('a.blend')->animation(1, 10)->renderVideo('a.mp4')->toArray())->not->toContain('--render-anim')
        ->and(generatedStep(Blender::render('a.blend')->renderVideo('a.mp4')->frame(2)->toArray(), 'render_video'))->toBeNull()
        ->and(generatedStep(Blender::render('a.blend')->renderVideo('a.mp4')->animation()->toArray(), 'render_video'))->toBeNull()
        ->and(generatedStep(Blender::render('a.blend')->renderVideo('a.mp4')->renderStill('a.png')->toArray(), 'render_video'))->toBeNull();
});

it('validates the video settings', function () {
    $blender = Blender::render('a.blend');

    expect(fn () => $blender->renderVideo('a.gif'))->toThrow(UnsupportedFormat::class)
        ->and(fn () => $blender->renderVideo('a'))->toThrow(UnsupportedFormat::class)
        ->and(fn () => $blender->renderVideo("a\0.mp4"))->toThrow(InvalidArgument::class)
        ->and(fn () => $blender->renderVideo('a.mp4', start: 10, end: 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->renderVideo('a.mp4', step: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->renderVideo('a.mp4', fps: 0))->toThrow(InvalidArgumentException::class)
        ->and(generatedStep($blender->toArray(), 'render_video'))->toBeNull();
});

it('applies scene overrides in order', function () {
    $blender = Blender::render('/files/scene.blend')
        ->scene('Studio')
        ->withoutLights()
        ->addLight(LightType::Sun, location: [0, 0, 10], energy: 5, size: 2.5)
        ->addLight('area', [1, 2, 3], target: [0, 0, 1], color: [1, 0.9, 0.8], name: 'Box')
        ->light('Key', energy: 800, color: [1, 1, 1])
        ->background([0.1, 0.2, 0.3], strength: 2)
        ->environment('/hdri/studio.hdr', strength: 0.5, rotation: 90)
        ->materialColor('Wood', [0.8, 0.4, 0.1])
        ->materialColor('Glass', [1, 1, 1, 0.2])
        ->assignMaterial('Chair', 'Wood')
        ->samples(4);

    $command = $blender->toArray();
    $overrides = generatedStep($command, 'apply_scene_overrides');

    expect($overrides['scene_name'])->toBe('Studio')
        ->and($overrides['overrides'])->toEqual($blender->sceneOverrides())
        ->and($overrides['overrides'])->toEqual([
            ['action' => 'hide_lights'],
            ['action' => 'add_light', 'type' => 'SUN', 'location' => [0.0, 0.0, 10.0], 'target' => null, 'energy' => 5.0, 'color' => null, 'size' => 2.5, 'name' => null],
            ['action' => 'add_light', 'type' => 'AREA', 'location' => [1.0, 2.0, 3.0], 'target' => [0.0, 0.0, 1.0], 'energy' => null, 'color' => [1.0, 0.9, 0.8], 'size' => null, 'name' => 'Box'],
            ['action' => 'light', 'name' => 'Key', 'energy' => 800.0, 'color' => [1.0, 1.0, 1.0]],
            ['action' => 'background', 'color' => [0.1, 0.2, 0.3], 'strength' => 2.0],
            ['action' => 'environment', 'path' => '/hdri/studio.hdr', 'strength' => 0.5, 'rotation' => 90.0],
            ['action' => 'material', 'name' => 'Wood', 'color' => [0.8, 0.4, 0.1]],
            ['action' => 'material', 'name' => 'Glass', 'color' => [1.0, 1.0, 1.0, 0.2]],
            ['action' => 'assign', 'object' => 'Chair', 'material' => 'Wood'],
        ]);

    // The overrides run after the user scripts and before the render settings.
    $steps = array_values(array_filter($command, fn (string $argument) => str_contains($argument, 'import laravel_blender')));

    expect($steps)->toHaveCount(2)
        ->and($steps[0])->toContain('lb.apply_scene_overrides(')
        ->and($steps[1])->toContain('lb.apply_render_settings(');
});

it('has no scene overrides by default', function () {
    expect(generatedStep(Blender::render('a.blend')->toArray(), 'apply_scene_overrides'))->toBeNull()
        ->and(Blender::render('a.blend')->sceneOverrides())->toBe([])
        ->and(Blender::open('a.blend')->background([1, 1, 1])->toArray())->toContain('--python-exit-code');
});

it('validates the scene overrides', function () {
    $blender = Blender::render('a.blend');

    expect(fn () => $blender->background([1, 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background([1, 1, 1, 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background([1, -1, 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background(['r' => 1, 'g' => 1, 'b' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background([1, '1', 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background([1, NAN, 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->background([1, 1, 1], strength: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->environment("/a\0.hdr"))->toThrow(InvalidArgument::class)
        ->and(fn () => $blender->light(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->light('Key', energy: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->addLight('laser'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->addLight(location: [1, 2]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->addLight(size: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->materialColor('Wood', [1, 1, 1, 1, 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $blender->assignMaterial('', 'Wood'))->toThrow(InvalidArgumentException::class)
        ->and($blender->sceneOverrides())->toBe([]);
});

it('adds the python exit code for generated steps', function () {
    expect(Blender::open('a.blend')->samples(1)->toArray())->toContain('--python-exit-code')
        ->and(Blender::open('a.blend')->renderStill('a.png')->toArray())->toContain('--python-exit-code')
        ->and(Blender::open('a.blend')->renderVideo('a.mp4')->toArray())->toContain('--python-exit-code');
});

it('never lets the opened file be read as a blender option', function (string $file, string $expected) {
    $command = Blender::open($file)->toArray();

    expect($command[4])->toBe($expected)
        ->and($command)->toHaveCount(5);
})->with([
    'short option' => ['-y', '.'.DIRECTORY_SEPARATOR.'-y'],
    'long option' => ['--python-expr', '.'.DIRECTORY_SEPARATOR.'--python-expr'],
    'relative file' => ['-x.blend', '.'.DIRECTORY_SEPARATOR.'-x.blend'],
    'absolute file' => ['/uploads/-x.blend', '/uploads/-x.blend'],
    'regular relative file' => ['scenes/a.blend', 'scenes/a.blend'],
]);

it('keeps option values right after their option', function () {
    $command = Blender::open('-a.blend')
        ->scene('-Scene')
        ->engine('-E')
        ->output('-out/frame_#')
        ->format('-png')
        ->python('-setup.py')
        ->pythonExpression('-1')
        ->frame(-1)
        ->toArray();

    expect(array_slice($command, 4))->toBe([
        '.'.DIRECTORY_SEPARATOR.'-a.blend',
        '--scene', '-Scene',
        '--engine', '-E',
        '--render-output', '-out/frame_#',
        '--render-format', '-PNG',
        '--python-exit-code', '1',
        '--python', '-setup.py',
        '--python-expr', '-1',
        '--render-frame', '-1',
    ]);
});

it('can emit script arguments inline', function () {
    $command = Blender::make()
        ->withArguments(['--output' => '-model.glb', '--flag' => true, '--empty' => null, 'positional'], inline: true)
        ->toArray();

    expect(array_slice($command, array_search('--', $command, true)))->toBe([
        '--', '--output=-model.glb', '--flag=true', '--empty', 'positional',
    ]);
});

it('rejects arguments containing NUL bytes', function (Closure $callback) {
    $callback(Blender::make());
})->with([
    'file' => [fn (PendingBlender $blender) => $blender->open("scene.blend\0.py")],
    'python script' => [fn (PendingBlender $blender) => $blender->python("setup\0.py")],
    'output' => [fn (PendingBlender $blender) => $blender->output("/renders/\0frame")],
    'scene' => [fn (PendingBlender $blender) => $blender->scene("Scene\0")->toArray()],
    'script argument' => [fn (PendingBlender $blender) => $blender->withArguments(['--name' => "a\0b"])->toArray()],
    'raw option' => [fn (PendingBlender $blender) => $blender->withOptions("--\0")->toArray()],
])->throws(InvalidArgument::class, 'contains a NUL byte');

it('does not run the process when an argument contains a NUL byte', function () {
    Process::fake();

    expect(fn () => Blender::make()->scene("Scene\0")->run())->toThrow(InvalidArgument::class);

    Process::assertNothingRan();
});
