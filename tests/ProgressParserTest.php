<?php

declare(strict_types=1);

use Maize\Blender\Progress\FrameCount;
use Maize\Blender\Progress\ProgressParser;
use Maize\Blender\Progress\RenderProgress;

/**
 * Output of a Cycles render with Blender 4.0 (trimmed): 2 frames, 8 samples.
 */
function blender4Animation(): string
{
    $frame = fn (int $frame) => <<<OUT
        Fra:{$frame} Mem:9.71M (Peak 9.71M) | Time:00:00.00 | Mem:0.00M, Peak:0.00M | Scene, ViewLayer | Synchronizing object | Cube
        Fra:{$frame} Mem:9.55M (Peak 9.71M) | Time:00:00.00 | Mem:0.00M, Peak:0.00M | Scene, ViewLayer | Loading render kernels (may take a few minutes the first time)
        Fra:{$frame} Mem:9.63M (Peak 9.71M) | Time:00:00.00 | Mem:0.00M, Peak:0.00M | Scene, ViewLayer | Updating Scene BVH | Building BVH 0%
        Fra:{$frame} Mem:10.63M (Peak 10.63M) | Time:00:00.00 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 0/8
        Fra:{$frame} Mem:10.68M (Peak 10.68M) | Time:00:00.00 | Remaining:00:00.00 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 1/8
        Fra:{$frame} Mem:10.69M (Peak 10.69M) | Time:00:00.01 | Remaining:00:00.00 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 4/8
        Fra:{$frame} Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 8/8
        Fra:{$frame} Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Finished
        Saved: '/tmp/render/frame_000{$frame}.png'
        Time: 00:00.19 (Saving: 00:00.18)

        OUT;

    return "Blender 4.0.2\nRead blend: \"/tmp/cube.blend\"\n".$frame(1).$frame(2)."\nBlender quit\n";
}

/**
 * The same render with the unified logger of Blender 5 (timestamp and category prefixes,
 * and a space after "Fra:"), as printed by Blender 5.3 in CI.
 */
function blender5Animation(): string
{
    $frame = fn (int $frame) => <<<OUT
        00:00.371  render           | Rendering frame {$frame}
        00:00.371  render           | Engine: Cycles
        00:00.373  render           | Fra: {$frame} | Mem: 0M | Synchronizing object | Cube
        00:00.374  render           | Fra: {$frame} | Mem: 1M | Updating Scene BVH | Building BVH 0%
        00:00.374  render           | Fra: {$frame} | Mem: 1M | Sample 0/8
        00:00.374  render           | Fra: {$frame} | Remaining: 00:00.00 | Mem: 1M | Sample 4/8
        00:00.375  render           | Fra: {$frame} | Mem: 1M | Sample 8/8
        00:00.375  render           | Fra: {$frame} | Mem: 1M | Finished
        00:00.376  render           | Saved: '/tmp/render/frame_000{$frame}.png'
        00:00.376  render           | Time: 00:00.00 (Saving: 00:00.00)

        OUT;

    return $frame(1).$frame(2);
}

/**
 * @return array<int, RenderProgress>
 */
function parseOutput(string $output, ?int $totalFrames = null, string $type = 'out', int $chunkSize = 0): array
{
    $parser = new ProgressParser($totalFrames);
    $reported = [];

    foreach ($chunkSize > 0 ? str_split($output, $chunkSize) : [$output] as $chunk) {
        array_push($reported, ...$parser->feed($type, $chunk));
    }

    return [...$reported, ...$parser->flush()];
}

/**
 * @param  array<int, RenderProgress>  $reported
 * @return array<int, float>
 */
function percents(array $reported): array
{
    return array_map(fn (RenderProgress $progress) => $progress->percent, $reported);
}

it('parses the progress of a Blender 4 animation', function () {
    $reported = parseOutput(blender4Animation(), totalFrames: 2);

    expect(percents($reported))->toBe([0.0, 0.0, 6.25, 25.0, 50.0, 50.0, 50.0, 50.0, 56.25, 75.0, 100.0, 100.0]);

    $sample = $reported[3];

    expect($sample)
        ->frame->toBe(1)
        ->totalFrames->toBe(2)
        ->framesCompleted->toBe(0)
        ->samplesDone->toBe(4)
        ->samplesTotal->toBe(8)
        ->tilesDone->toBeNull()
        ->tilesTotal->toBeNull()
        ->savedFile->toBeNull()
        ->line->toContain('| Sample 4/8')
        ->and($sample->frameSaved())->toBeFalse();

    $saved = array_values(array_filter($reported, fn (RenderProgress $progress) => $progress->frameSaved()));

    expect(array_map(fn (RenderProgress $progress) => [$progress->frame, $progress->savedFile, $progress->framesCompleted], $saved))->toBe([
        [1, '/tmp/render/frame_0001.png', 1],
        [2, '/tmp/render/frame_0002.png', 2],
    ]);
});

it('parses the progress of a Blender 5 animation written to stderr', function () {
    $reported = parseOutput(blender5Animation(), totalFrames: 2, type: 'err');

    expect(percents($reported))->toBe([0.0, 0.0, 25.0, 50.0, 50.0, 50.0, 50.0, 75.0, 100.0, 100.0])
        ->and(array_values(array_filter(array_map(fn (RenderProgress $progress) => $progress->savedFile, $reported))))
        ->toBe(['/tmp/render/frame_0001.png', '/tmp/render/frame_0002.png']);
});

it('reports the progress of the current frame when the number of frames is unknown', function () {
    $reported = parseOutput(blender4Animation());

    expect(percents($reported))->toBe([0.0, 0.0, 12.5, 50.0, 100.0, 100.0, 0.0, 0.0, 12.5, 50.0, 100.0, 100.0])
        ->and(collect($reported)->pluck('totalFrames')->unique()->all())->toBe([null])
        ->and(collect($reported)->pluck('frame')->unique()->values()->all())->toBe([1, 2]);
});

it('parses a single frame', function () {
    $output = <<<'OUT'
        Fra:12 Mem:10.63M (Peak 10.63M) | Time:00:01.20 | Remaining:00:03.10 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 64/128
        Fra:12 Mem:10.63M (Peak 10.63M) | Time:00:04.20 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 128/128
        Saved: '/renders/frame_0012.png'
        OUT;

    $reported = parseOutput($output, totalFrames: 1);

    expect(percents($reported))->toBe([50.0, 100.0, 100.0])
        ->and($reported[0]->frame)->toBe(12)
        ->and($reported[2]->savedFile)->toBe('/renders/frame_0012.png');
});

it('buffers lines split across chunks', function (int $chunkSize) {
    expect(percents(parseOutput(blender4Animation(), totalFrames: 2, chunkSize: $chunkSize)))
        ->toBe(percents(parseOutput(blender4Animation(), totalFrames: 2)));
})->with([1, 7, 64, 333]);

it('handles CRLF line endings', function () {
    $output = str_replace("\n", "\r\n", blender4Animation());

    $reported = parseOutput($output, totalFrames: 2, chunkSize: 5);

    expect(percents($reported))->toBe([0.0, 0.0, 6.25, 25.0, 50.0, 50.0, 50.0, 50.0, 56.25, 75.0, 100.0, 100.0])
        ->and($reported[5]->savedFile)->toBe('/tmp/render/frame_0001.png')
        ->and($reported[0]->line)->not->toContain("\r");
});

it('buffers stdout and stderr separately', function () {
    $parser = new ProgressParser(1);

    expect($parser->feed('out', 'Fra:1 Mem:1M | Sam'))->toBe([])
        ->and($parser->feed('err', "Some warning\nFra:1 Mem:1M | "))->toBe([])
        ->and($parser->feed('out', "ple 2/4\n")[0]->samplesDone)->toBe(2)
        ->and($parser->feed('err', "Sample 3/4\n")[0]->samplesDone)->toBe(3);
});

it('parses the last line without a line break when flushed', function () {
    $parser = new ProgressParser;

    expect($parser->feed('out', 'Fra:3 Mem:1M | Sample 1/2'))->toBe([])
        ->and($parser->flush()[0]->percent)->toBe(50.0)
        ->and($parser->flush())->toBe([]);
});

it('parses EEVEE samples and tiles', function () {
    $reported = parseOutput(<<<'OUT'
        Fra:1 Mem:30.00M (Peak 30.00M) | Time:00:00.10 | Rendering 16 / 64 samples
        Fra:2 Mem:30.00M (Peak 30.00M) | Time:00:00.10 | Remaining:00:00.30 | Mem:1.00M | Scene, ViewLayer | Rendered 1/4 Tiles, Sample 64/128
        Fra:2 Mem:30.00M (Peak 30.00M) | Time:00:00.10 | Mem:1.00M | Scene, ViewLayer | Rendered 3/4 Tiles
        OUT, totalFrames: 2);

    expect($reported[0])->samplesDone->toBe(16)->samplesTotal->toBe(64)->percent->toBe(12.5)
        ->and($reported[1])->tilesDone->toBe(1)->tilesTotal->toBe(4)->samplesDone->toBe(64)->percent->toBe(56.25)
        // The last reported samples are those of the tile being rendered.
        ->and($reported[2])->tilesDone->toBe(3)->percent->toBe(81.25);
});

it('ignores unknown lines and malformed status lines', function (string $line) {
    expect(parseOutput($line."\n"))->toBe([]);
})->with([
    'empty' => '',
    'blender version' => 'Blender 4.0.2 (hash 9be62e85b727 built 2023-12-05 08:32:35)',
    'python print' => 'Frame: 12 | Sample 4/8',
    'traceback' => 'Traceback (most recent call last):',
    'json payload' => '@@LARAVEL_BLENDER_JSON@@{"Fra:1": "Sample 1/2"}',
    'binary garbage' => "\x00\xff\xfe Fra:x Sample /",
    'saved blend file' => 'Info: Saved "scene.blend"',
]);

it('never throws on invalid UTF-8 or huge lines', function () {
    $parser = new ProgressParser(2);

    expect($parser->feed('out', "\xC3\x28 Fra:1 Mem:1M | Sample 1/0\n"))->toBeArray()
        ->and($parser->feed('out', str_repeat('x', 200_000)))->toBe([])
        ->and($parser->feed('out', "\nFra:1 Mem:1M | Sample 1/2\n")[0]->percent)->toBe(25.0);
});

it('does not report lines that do not change the progress', function () {
    $reported = parseOutput(<<<'OUT'
        Fra:1 Mem:9.63M | Scene, ViewLayer | Updating Objects
        Fra:1 Mem:9.63M | Scene, ViewLayer | Updating Meshes
        Fra:1 Mem:9.63M | Scene, ViewLayer | Sample 1/2
        Fra:1 Mem:9.63M | Scene, ViewLayer | Sample 1/2
        OUT);

    expect(percents($reported))->toBe([0.0, 50.0]);
});

it('never reports a decreasing overall progress', function () {
    $reported = parseOutput(<<<'OUT'
        Fra:1 Mem:1M | Sample 2/2
        Saved: '/r/1.png'
        Fra:1 Mem:1M | Compositing
        Fra:2 Mem:1M | Sample 1/2
        Fra:3 Mem:1M | Sample 1/2
        OUT, totalFrames: 3);

    $percents = percents($reported);
    $sorted = $percents;
    sort($sorted);

    expect($percents)->toBe($sorted)
        ->and(end($percents))->toBe(83.33);
});

it('parses the progress of a video render', function () {
    $frame = fn (int $frame) => <<<OUT
        Fra:{$frame} Mem:10.63M (Peak 10.63M) | Time:00:00.00 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 0/2
        Fra:{$frame} Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 2/2
        Fra:{$frame} Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Finished
        Append frame {$frame}
        Time: 00:00.00 (Saving: 00:00.00)

        OUT;

    $reported = parseOutput($frame(1).$frame(2)."Saved: '/tmp/render/clip.mp4'\n", totalFrames: 2);

    expect(percents($reported))->toBe([0.0, 50.0, 50.0, 50.0, 100.0, 100.0, 100.0])
        ->and(array_map(fn (RenderProgress $progress) => $progress->framesCompleted, $reported))->toBe([0, 0, 1, 1, 1, 2, 2])
        ->and(array_values(array_filter(array_map(fn (RenderProgress $progress) => $progress->savedFile, $reported))))
        ->toBe(['/tmp/render/clip.mp4']);
});

it('parses the progress of a Blender 5 video render without status lines', function () {
    $output = <<<'OUT'
        00:00.239  blend            | Read blend: "/tmp/cube.blend"
        00:00.302  render           | Video append frame 1
        00:00.306  render           | Video append frame 2
        00:00.309  render           | Video append frame 3
        Saved: '/tmp/videos/cube.mp4'
        OUT;

    $reported = parseOutput($output."\n", totalFrames: 3, type: 'err');

    expect(percents($reported))->toBe([33.33, 66.67, 100.0, 100.0])
        ->and(array_map(fn (RenderProgress $progress) => [$progress->frame, $progress->framesCompleted], $reported))
        ->toBe([[1, 1], [2, 2], [3, 3], [3, 3]])
        ->and(end($reported)->savedFile)->toBe('/tmp/videos/cube.mp4');
});

it('counts the frames of a range', function (?int $start, ?int $end, ?int $step, ?int $expected) {
    expect(FrameCount::ofRange($start, $end, $step))->toBe($expected);
})->with([
    'range' => [1, 10, null, 10],
    'range with step' => [1, 10, 3, 4],
    'single frame' => [5, 5, null, 1],
    'unknown start' => [null, 10, null, null],
    'unknown end' => [1, null, null, null],
    'reversed' => [10, 1, null, null],
    'invalid step' => [1, 10, 0, null],
]);

it('counts every render of the same frame saved to another file', function () {
    $view = fn (string $file) => <<<OUT
        Fra:1 Mem:10.63M (Peak 10.63M) | Time:00:00.00 | Mem:1.09M, Peak:1.09M | Scene, ViewLayer | Sample 0/4
        Fra:1 Mem:10.69M (Peak 10.69M) | Time:00:00.02 | Mem:1.12M, Peak:1.12M | Scene, ViewLayer | Sample 4/4
        Saved: '{$file}'

        OUT;

    $reported = parseOutput($view('/tmp/front.png').$view('/tmp/side.png').$view('/tmp/top.png'), totalFrames: 3);

    expect(end($reported)->framesCompleted)->toBe(3)
        ->and(end($reported)->percent)->toBe(100.0);
});

it('does not count the other files saved along with a frame', function () {
    $output = "Fra:1 Mem:1M | Sample 4/4\nSaved: '/tmp/frame_0001.png'\nSaved: '/tmp/depth_0001.exr'\nSaved: '/tmp/frame_0001.png'\n"
        ."Fra:2 Mem:1M | Sample 4/4\nSaved: '/tmp/frame_0002.png'\nSaved: '/tmp/depth_0002.exr'\n";

    $reported = parseOutput($output, totalFrames: 4);

    expect(end($reported)->framesCompleted)->toBe(2)
        ->and(end($reported)->percent)->toBe(50.0)
        ->and(array_values(array_filter(array_map(fn (RenderProgress $progress) => $progress->savedFile, $reported))))->toHaveCount(5);
});

it('counts the frames to render', function (array $render, bool $still, ?int $expected) {
    expect(FrameCount::of($render, $still))->toBe($expected);
})->with([
    'nothing' => [[], false, null],
    'still' => [[], true, 1],
    'single frame' => [['--render-frame', '12'], false, 1],
    'frame list' => [['--render-frame', '1,3,+1,-1'], false, 4],
    'frame range' => [['--render-frame', '1..10,20'], false, 11],
    'relative range' => [['--render-frame', '+2..+4'], false, 3],
    'mixed range' => [['--render-frame', '2..-1'], false, null],
    'reversed range' => [['--render-frame', '10..1'], false, null],
    'animation' => [['--frame-start', '1', '--frame-end', '10', '--render-anim'], false, 10],
    'animation with step' => [['--frame-start', '1', '--frame-end', '10', '--frame-jump', '3', '--render-anim'], false, 4],
    'animation without range' => [['--render-anim'], false, null],
    'animation without end' => [['--frame-start', '5', '--render-anim'], false, null],
]);
