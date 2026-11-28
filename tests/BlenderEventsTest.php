<?php

declare(strict_types=1);

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Maize\Blender\BlenderResult;
use Maize\Blender\Concurrency\SlotPool;
use Maize\Blender\Events\BlenderFailed;
use Maize\Blender\Events\BlenderFinished;
use Maize\Blender\Events\BlenderStarted;
use Maize\Blender\Exceptions\BlenderProcessFailed;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;
use Maize\Blender\Facades\Blender;
use Maize\Blender\Progress\RenderProgress;
use Maize\Blender\Support\ObservedProcess;

/**
 * A shell script standing in for the Blender binary: it ignores its arguments and runs the given script.
 */
function fakeBinary(string $script): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        test()->markTestSkipped('The fake binary is a shell script.');
    }

    $path = temporaryDirectory().'/blender';
    file_put_contents($path, "#!/bin/sh\n".$script."\n");
    chmod($path, 0755);

    return $path;
}

$cyclesOutput = <<<'OUT'
    Blender 4.2.0
    Fra:1 Mem:10.63M (Peak 10.63M) | Time:00:00.00 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 0/2
    Fra:1 Mem:10.68M (Peak 10.68M) | Time:00:00.01 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 1/2
    Fra:1 Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 2/2
    Saved: '/renders/frame_0001.png'
    Time: 00:00.19 (Saving: 00:00.18)
    Fra:2 Mem:10.68M (Peak 10.68M) | Time:00:00.01 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 1/2
    Fra:2 Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 2/2
    Saved: '/renders/frame_0002.png'

    Blender quit
    OUT;

it('fires the started and finished events', function () {
    Event::fake();
    Process::fake(['*' => Process::result("Saved: '/renders/frame_0001.png'\n")]);

    $pending = Blender::render('/scenes/a.blend')->frame(1);
    $result = $pending->run();

    Event::assertDispatchedTimes(BlenderStarted::class, 1);
    Event::assertDispatched(BlenderStarted::class, fn (BlenderStarted $event) => $event->blender === $pending
        && $event->command === $pending->toArray()
        && ! $event->async);
    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => $event->result === $result
        && $event->blender === $pending
        && $event->savedFiles === ['/renders/frame_0001.png']
        && $event->duration >= 0);
    Event::assertNotDispatched(BlenderFailed::class);
});

it('fires the failed event', function (string $output, int $exitCode) {
    Event::fake();
    Process::fake(['*' => Process::result(output: $output, exitCode: $exitCode)]);

    $result = Blender::open('/scenes/a.blend')->run();

    Event::assertDispatched(BlenderStarted::class);
    Event::assertDispatched(BlenderFailed::class, fn (BlenderFailed $event) => $event->result === $result && $event->exception === null);
    Event::assertNotDispatched(BlenderFinished::class);
})->with([
    'exit code' => ['', 1],
    'fatal message' => ['Error: Cannot read file "/scenes/a.blend": No such file or directory', 0],
]);

it('fires the failed event before throwing', function () {
    Event::fake();
    Process::fake(['*' => Process::result(exitCode: 1)]);

    expect(fn () => Blender::open('/scenes/a.blend')->runOrFail())->toThrow(BlenderProcessFailed::class);

    Event::assertDispatched(BlenderFailed::class);
});

it('fires the failed event when the process times out', function () {
    Event::fake();

    $pending = Blender::make()->binary(fakeBinary('echo "Fra:1 Mem:1M | Sample 1/4"; sleep 5'))->timeout(1);

    expect(fn () => $pending->run())->toThrow(ProcessTimedOutException::class);

    Event::assertDispatched(BlenderFailed::class, fn (BlenderFailed $event) => $event->exception instanceof ProcessTimedOutException
        && str_contains($event->result->output(), 'Sample 1/4'));
    Event::assertNotDispatched(BlenderFinished::class);
});

it('reports the progress in real time and calls the output callback too', function () {
    Event::fake();

    $binary = fakeBinary(<<<'SH'
        printf 'Fra:1 Mem:1M | Scene, ViewLayer | Sam'
        sleep 0.2
        printf 'ple 1/2\r\nFra:1 Mem:1M | Scene, ViewLayer | Sample 2/2\r\n'
        sleep 0.2
        echo "00:00.731  image  | Saved: '/renders/frame_0001.png'" >&2
        sleep 0.2
        printf 'Fra:2 Mem:1M | Scene, ViewLayer | Sample 2/2\nSaved: "/renders/frame_0002.png"'
        SH);

    $reported = [];
    $saved = [];
    $output = '';

    $result = Blender::make()
        ->binary($binary)
        ->animation(1, 2)
        ->onProgress(function (RenderProgress $progress) use (&$reported) {
            $reported[] = $progress;
        })
        ->onFrameSaved(function (string $path, RenderProgress $progress) use (&$saved) {
            $saved[] = [$path, $progress->frame];
        })
        ->run(function (string $type, string $buffer) use (&$output) {
            $output .= $buffer;
        });

    expect(array_map(fn (RenderProgress $progress) => $progress->percent, $reported))->toBe([25.0, 50.0, 50.0, 100.0, 100.0])
        ->and($saved)->toBe([['/renders/frame_0001.png', 1], ['/renders/frame_0002.png', 2]])
        ->and($output)->toContain('Sample 1/2', "Saved: '/renders/frame_0001.png'", 'Saved: "/renders/frame_0002.png"')
        ->and($result->savedFiles())->toContain('/renders/frame_0001.png', '/renders/frame_0002.png');

    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => count($event->savedFiles) === 2);
});

it('passes the output callback through when nobody listens to the progress', function () {
    Process::fake(['*' => Process::result('Fra:1 Mem:1M | Sample 1/2')]);

    $result = Blender::render('/scenes/a.blend')->run(fn () => null);

    expect($result)->toBeInstanceOf(BlenderResult::class)->and($result->successful())->toBeTrue();
});

it('fires the finished event and reports the progress when waiting for a started process', function () use ($cyclesOutput) {
    Event::fake();
    Process::fake(['*' => Process::describe()->output($cyclesOutput)]);

    $percents = [];
    $lines = 0;

    $process = Blender::render('/scenes/a.blend')
        ->animation(1, 2)
        ->onProgress(function (RenderProgress $progress) use (&$percents) {
            $percents[] = $progress->percent;
        })
        ->start(function () use (&$lines) {
            $lines++;
        });

    expect($process)->toBeInstanceOf(ObservedProcess::class);

    Event::assertDispatched(BlenderStarted::class, fn (BlenderStarted $event) => $event->async);
    Event::assertNotDispatched(BlenderFinished::class);

    $result = new BlenderResult($process->wait());

    expect($percents)->toBe([0.0, 25.0, 50.0, 50.0, 75.0, 100.0, 100.0])
        ->and($lines)->toBeGreaterThan(0)
        ->and($result->savedFiles())->toBe(['/renders/frame_0001.png', '/renders/frame_0002.png']);

    Event::assertDispatchedTimes(BlenderFinished::class, 1);

    $process->wait();

    Event::assertDispatchedTimes(BlenderFinished::class, 1);
});

it('replaces the output callback given to start() with the one given to wait()', function () use ($cyclesOutput) {
    Process::fake(['*' => Process::describe()->output($cyclesOutput)]);

    $started = $waited = 0;
    $reported = 0;

    $process = Blender::render('/scenes/a.blend')
        ->onProgress(function () use (&$reported) {
            $reported++;
        })
        ->start(function () use (&$started) {
            $started++;
        });

    $process->wait(function () use (&$waited) {
        $waited++;
    });

    expect($started)->toBe(0)
        ->and($waited)->toBeGreaterThan(0)
        ->and($reported)->toBe(7)
        ->and($process->command())->toContain('/scenes/a.blend')
        ->and($process->running())->toBeFalse();
});

it('fires the events with Blender::fake()', function () use ($cyclesOutput) {
    Event::fake();
    Blender::fake(['/scenes/a.blend' => Blender::result($cyclesOutput)]);

    $percents = [];
    $saved = [];
    $output = '';

    $result = Blender::render('/scenes/a.blend')
        ->animation(1, 2)
        ->onProgress(function (RenderProgress $progress) use (&$percents) {
            $percents[] = $progress->percent;
        })
        ->onFrameSaved(function (string $path) use (&$saved) {
            $saved[] = $path;
        })
        ->run(function (string $type, string $buffer) use (&$output) {
            $output .= $buffer;
        });

    expect($percents)->toBe([0.0, 25.0, 50.0, 50.0, 75.0, 100.0, 100.0])
        ->and($saved)->toBe(['/renders/frame_0001.png', '/renders/frame_0002.png'])
        ->and($output)->toBe($result->output());

    Blender::assertRendered('/scenes/a.blend');
    Event::assertDispatched(BlenderStarted::class);
    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => $event->result === $result
        && $event->savedFiles === ['/renders/frame_0001.png', '/renders/frame_0002.png']);
});

it('fires the events for started processes with Blender::fake()', function () {
    Event::fake();
    Blender::fake(['*' => Blender::result(exitCode: 1)]);

    $saved = [];

    $process = Blender::render('/scenes/a.blend')->onFrameSaved(function (string $path) use (&$saved) {
        $saved[] = $path;
    })->start();

    Event::assertDispatched(BlenderStarted::class, fn (BlenderStarted $event) => $event->async);
    Event::assertNotDispatched(BlenderFailed::class);

    expect($process->wait()->failed())->toBeTrue()->and($saved)->toBe([]);

    Event::assertDispatched(BlenderFailed::class);
    Event::assertNotDispatched(BlenderFinished::class);
});

it('fires the events for the default results of the fake', function () {
    Event::fake();
    Blender::fake();

    $saved = [];

    Blender::convert('/models/chair.glb', '/models/chair.obj');
    Blender::render('/scenes/a.blend')->renderStill('/renders/still.png')->onFrameSaved(function (string $path) use (&$saved) {
        $saved[] = $path;
    })->run();

    Event::assertDispatchedTimes(BlenderStarted::class, 2);
    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => $event->savedFiles === ['/renders/still.png']);

    expect($saved)->toBe(['/renders/still.png']);
});

it('reports the progress of a real process started asynchronously', function () {
    Event::fake();

    $binary = fakeBinary(<<<'SH'
        echo 'Fra:1 Mem:1M | Scene, ViewLayer | Sample 1/2'
        sleep 0.2
        printf "Fra:1 Mem:1M | Scene, ViewLayer | Sample 2/2\nSaved: '/renders/frame_0001.png'\n"
        SH);

    $percents = [];
    $output = '';

    $process = Blender::make()
        ->binary($binary)
        ->frame(1)
        ->onProgress(function (RenderProgress $progress) use (&$percents) {
            $percents[] = $progress->percent;
        })
        ->start(function (string $type, string $buffer) use (&$output) {
            $output .= $buffer;
        });

    Event::assertNotDispatched(BlenderFinished::class);

    $result = new BlenderResult($process->wait());

    expect($percents)->toBe([50.0, 100.0, 100.0])
        ->and($output)->toContain('Sample 1/2', 'Sample 2/2')
        ->and($result->savedFiles())->toBe(['/renders/frame_0001.png']);

    Event::assertDispatched(BlenderFinished::class, fn (BlenderFinished $event) => $event->savedFiles === ['/renders/frame_0001.png']);
});

it('fires the events once a concurrency slot is acquired', function () {
    config()->set('blender.concurrency', ['limit' => 1, 'store' => 'array', 'wait' => 0]);
    Event::fake();
    Process::fake(['*' => Process::result("Saved: '/renders/frame_0001.png'")]);

    $result = Blender::render('scene.blend')->run();

    expect($result->savedFiles())->toBe(['/renders/frame_0001.png']);

    Event::assertDispatched(BlenderStarted::class);
    Event::assertDispatched(BlenderFinished::class);

    // The slot is released after the run: a second invocation does not wait.
    Blender::render('scene.blend')->run();

    Event::assertDispatchedTimes(BlenderFinished::class, 2);
});

it('does not fire the events when no concurrency slot is available', function () {
    config()->set('blender.concurrency', ['limit' => 1, 'store' => 'array', 'wait' => 0]);
    Event::fake();
    Process::fake();

    $held = Cache::store('array')->lock(SlotPool::SLOT_LOCK.'0', 60);
    expect($held->get())->toBeTrue();

    expect(fn () => Blender::render('scene.blend')->run())
        ->toThrow(ConcurrencyLimitReached::class);

    Event::assertNotDispatched(BlenderStarted::class);
    Process::assertNothingRan();

    $held->release();
});
