<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Maize\Blender\Exceptions\BlenderException;
use Maize\Blender\Exceptions\BlenderProcessFailed;
use Maize\Blender\Facades\Blender;

it('parses the saved files', function () {
    Process::fake(['*' => Process::result(output: <<<'OUT'
        Fra:1 Mem:12.00M | Rendering
        Saved: '/renders/frame_0001.png'
         Time: 00:01.20 (Saving: 00:00.01)
        Saved: '/renders/frame_0002.png'
        Blender quit
        OUT)]);

    expect(Blender::render('scene.blend')->run()->savedFiles())->toBe([
        '/renders/frame_0001.png',
        '/renders/frame_0002.png',
    ]);
});

it('parses the saved files from the Blender 5 logger, on stderr too', function () {
    Process::fake(['*' => Process::result(
        output: "12:00:01.123  render           | Saved: '/renders/frame_0001.png'",
        errorOutput: '12:00:02.456  image            | Saved: "/renders/frame_0002.png"',
    )]);

    expect(Blender::render('scene.blend')->run()->savedFiles())->toBe([
        '/renders/frame_0001.png',
        '/renders/frame_0002.png',
    ]);
});

it('decodes the json payload', function () {
    Process::fake(['*' => Process::result(output: "Blender 4.2\n@@LARAVEL_BLENDER_JSON@@{\"a\":1}\n@@LARAVEL_BLENDER_JSON@@{\"objects\":[{\"name\":\"Cube\"}]}\nBlender quit")]);

    $result = Blender::python('...')->run();

    expect($result->json())->toBe(['objects' => [['name' => 'Cube']]])
        ->and($result->json('objects.0.name'))->toBe('Cube')
        ->and($result->json('missing', 'default'))->toBe('default');
});

it('throws when there is no json payload', function () {
    Process::fake();

    Blender::python('...')->run()->json();
})->throws(BlenderException::class, 'does not contain a JSON payload');

it('treats unreadable files as failures even with exit code 0', function () {
    Process::fake(['*' => Process::result(output: "Error: Cannot read file \"/missing.blend\": No such file or directory\n\nBlender quit")]);

    $result = Blender::open('/missing.blend')->run();

    expect($result->successful())->toBeFalse()
        ->and($result->errors())->toBe(['Error: Cannot read file "/missing.blend": No such file or directory']);
});

it('collects python tracebacks', function () {
    Process::fake(['*' => Process::result(
        output: "Error: script failed, file: 'setup.py', exiting.",
        errorOutput: "Traceback (most recent call last):\n  File \"setup.py\", line 1, in <module>\nValueError: boom\n",
        exitCode: 1,
    )]);

    $result = Blender::script('setup.py')->run();

    expect($result->failed())->toBeTrue()
        ->and($result->errors())->toBe([
            "Error: script failed, file: 'setup.py', exiting.",
            "Traceback (most recent call last):\n  File \"setup.py\", line 1, in <module>\nValueError: boom",
        ]);

    expect(fn () => $result->throw())->toThrow(BlenderProcessFailed::class, 'ValueError: boom');
});

it('returns itself when throwing on success', function () {
    Process::fake();

    $result = Blender::make()->run();

    expect($result->throw())->toBe($result)
        ->and($result->throwIf(true))->toBe($result);
});

it('runs or fails', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);

    Blender::make()->runOrFail();
})->throws(BlenderProcessFailed::class, 'exit code 1');
