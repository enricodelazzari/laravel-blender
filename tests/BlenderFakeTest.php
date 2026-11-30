<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Maize\Blender\Blender as BlenderService;
use Maize\Blender\Facades\Blender;
use Maize\Blender\Testing\BlenderFake;
use Maize\Blender\Testing\RecordedInvocation;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;

it('does not run any process and records renders', function () {
    Process::preventStrayProcesses();
    Blender::fake();

    $result = Blender::render('/scenes/a.blend')->frame(3)->run();

    expect($result->successful())->toBeTrue();

    Blender::assertRendered('/scenes/a.blend');
    Blender::assertRendered(null, fn (RecordedInvocation $i) => $i->frames() === ['3']);
    Blender::assertRanTimes('/scenes/a.blend', 1);
    Blender::assertNotRan('/scenes/b.blend');
});

it('asserts that nothing ran', function () {
    Blender::fake();

    Blender::assertNothingRan();

    Blender::open('/a.blend')->run();

    expect(fn () => Blender::assertNothingRan())->toThrow(AssertionFailedError::class);
});

it('fails assertions that did not happen', function () {
    Blender::fake();

    expect(fn () => Blender::assertRan('/a.blend'))->toThrow(AssertionFailedError::class)
        ->and(fn () => Blender::assertRendered())->toThrow(AssertionFailedError::class);
});

it('is injected through the container', function () {
    $fake = Blender::fake();

    expect(app(BlenderService::class))->toBe($fake);

    app(BlenderService::class)->python('print(1)')->run();

    Blender::assertRan(fn (RecordedInvocation $i) => $i->expressions() === ['print(1)']);
});

it('returns configured results by pattern', function () {
    Blender::fake([
        '/scenes/a.blend' => Blender::result(
            output: 'rendered',
            json: ['frames' => 1],
            savedFiles: ['/out/0001.png'],
        ),
        'broken.py' => Blender::result(errorOutput: 'boom', exitCode: 1),
        '*.glb' => 'plain output',
    ]);

    $result = Blender::render('/scenes/a.blend')->run();

    expect($result->output())->toContain('rendered')
        ->and($result->json('frames'))->toBe(1)
        ->and($result->savedFiles())->toBe(['/out/0001.png']);

    expect(Blender::script('/x/broken.py')->run()->failed())->toBeTrue();
    expect(Blender::open('/models/x.glb')->run()->output())->toBe('plain output'.PHP_EOL);
});

it('resolves results with a closure', function () {
    Blender::fake(fn (RecordedInvocation $i) => $i->file() === '/a.blend'
        ? Blender::result(exitCode: 1)
        : null);

    expect(Blender::open('/a.blend')->run()->failed())->toBeTrue()
        ->and(Blender::open('/b.blend')->run()->successful())->toBeTrue();
});

it('provides default payloads for convert and inspect', function () {
    Blender::fake();

    expect(Blender::convert('/in/m.fbx', '/out/m.glb'))->toBe('/out/m.glb')
        ->and(Blender::convert('/in/m.blend', '/out/n.glb'))->toBe('/out/n.glb')
        ->and(Blender::inspect('/in/m.blend'))->toHaveKey('scenes')
        ->and(Blender::inspect('/in/m.obj'))->toHaveKey('objects');

    Blender::assertConverted('/in/m.fbx', '/out/m.glb');
    Blender::assertConverted('/in/m.blend', '/out/n.glb');
    Blender::assertInspected('/in/m.blend');
    Blender::assertInspected('/in/m.obj');
    Blender::assertScriptRan('convert.py');
    Blender::assertScriptRan(Blender::scriptsPath('inspect.py'));

    expect(fn () => Blender::assertConverted('/in/m.fbx', '/out/other.glb'))->toThrow(AssertionFailedError::class);
});

it('exposes the invocation details', function () {
    Blender::fake();

    Blender::script('/s/run.py', ['--name' => 'x'], '/a.blend')->animation(1, 5)->start();

    Blender::assertRan(function (RecordedInvocation $i) {
        return $i->async()
            && $i->file() === '/a.blend'
            && $i->scripts() === ['/s/run.py']
            && $i->argument('--name') === 'x'
            && $i->rendersAnimation()
            && $i->pending()->toArray() === $i->command();
    });
});

it('can prevent stray invocations', function () {
    Blender::fake(['/a.blend' => 'ok'])->preventStrayInvocations();

    expect(Blender::open('/a.blend')->run()->successful())->toBeTrue();

    Blender::open('/other.blend')->run();
})->throws(RuntimeException::class, 'without a matching fake result');

it('fakes the version', function () {
    $fake = Blender::fake();

    expect(Blender::version())->toBe('4.2.0')->and(Blender::available())->toBeTrue();

    $fake->fakeVersion('5.0.1');

    expect(Blender::version())->toBe('5.0.1');
});

it('streams fake output to the callback', function () {
    Blender::fake(['*' => 'hello']);

    $chunks = [];

    Blender::open('/a.blend')->run(function (string $type, string $buffer) use (&$chunks) {
        $chunks[] = [$type, $buffer];
    });

    expect($chunks)->toHaveCount(1)->and($chunks[0][0])->toBe('out');
});

it('returns a BlenderFake instance', function () {
    expect(Blender::fake())->toBeInstanceOf(BlenderFake::class);
});

it('fakes thumbnails and still renders', function () {
    $fake = Blender::fake();

    expect(Blender::thumbnail('/in/chair.glb', '/out/chair.png', 256))->toBe('/out/chair.png')
        ->and(Blender::thumbnail('/in/scene.blend', '/out/scene.webp'))->toBe('/out/scene.webp')
        ->and(Blender::render('/in/scene.blend')->renderStill('/out/still.jpg')->run()->savedFiles())->toBe(['/out/still.jpg']);

    $fake->assertThumbnailed('/in/chair.glb', '/out/chair.png');
    $fake->assertThumbnailed('/in/scene.blend');

    expect(fn () => $fake->assertThumbnailed('/in/other.glb'))->toThrow(ExpectationFailedException::class);
});

it('fakes the conversion of several files', function () {
    $fake = Blender::fake();

    expect(Blender::convertMany(['/in/chair.fbx' => '/out/chair.glb', '/in/table.obj' => '/out/table.stl']))
        ->toBe(['/in/chair.fbx' => '/out/chair.glb', '/in/table.obj' => '/out/table.stl'])
        ->and($fake->recorded()[0]->conversions())->toBe(['/in/chair.fbx' => '/out/chair.glb', '/in/table.obj' => '/out/table.stl'])
        ->and($fake->recorded()[0]->isConversion())->toBeTrue();

    $fake->assertRanTimes('convert.py', 1);
    $fake->assertConverted('/in/chair.fbx', '/out/chair.glb');
    $fake->assertConverted('/in/table.obj', '/out/table.stl');

    expect(fn () => $fake->assertConverted('/in/chair.fbx', '/out/table.stl'))->toThrow(ExpectationFailedException::class);
});

it('fakes video renders', function () {
    $fake = Blender::fake();

    $result = Blender::render('/in/scene.blend')->renderVideo('/out/clip.mp4', start: 1, end: 24)->run();

    expect($result->savedFiles())->toBe(['/out/clip.mp4'])
        ->and($result->json('output'))->toBe('/out/clip.mp4')
        ->and($fake->recorded()[0]->rendersVideo())->toBeTrue()
        ->and($fake->recorded()[0]->videoPath())->toBe('/out/clip.mp4');

    $fake->assertRendered('/in/scene.blend');
    $fake->assertRenderedVideo();
    $fake->assertRenderedVideo('/in/scene.blend', '/out/clip.mp4');

    expect(fn () => $fake->assertRenderedVideo('/in/other.blend'))->toThrow(ExpectationFailedException::class)
        ->and(fn () => $fake->assertRenderedVideo(output: '/out/other.mp4'))->toThrow(ExpectationFailedException::class);
});

it('does not report still renders as videos', function () {
    $fake = Blender::fake();

    Blender::render('/in/scene.blend')->renderStill('/out/still.png')->run();

    expect($fake->recorded()[0]->rendersVideo())->toBeFalse()
        ->and(fn () => $fake->assertRenderedVideo())->toThrow(ExpectationFailedException::class);
});

it('fakes thumbnails from several points of view', function () {
    $fake = Blender::fake();

    expect(Blender::thumbnails('/in/chair.glb', ['/out/front.png' => ['azimuth' => 0], '/out/side.png' => ['azimuth' => 90]]))
        ->toBe(['/out/front.png', '/out/side.png'])
        ->and($fake->recorded()[0]->viewPaths())->toBe(['/out/front.png', '/out/side.png']);

    $fake->assertThumbnailed('/in/chair.glb');
    $fake->assertThumbnailed('/in/chair.glb', '/out/side.png');

    expect(fn () => $fake->assertThumbnailed('/in/chair.glb', '/out/back.png'))->toThrow(ExpectationFailedException::class);
});
