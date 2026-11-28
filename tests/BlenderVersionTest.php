<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Maize\Blender\Enums\Engine;
use Maize\Blender\Facades\Blender;
use Maize\Blender\PendingBlender;

beforeEach(fn () => config()->set('blender.binary', 'blender'));

function versionProbe(string $binary = 'blender'): Closure
{
    return fn (PendingProcess $process): bool => $process->command === [$binary, '--version'];
}

/**
 * Fake `<binary> --version` with the given outputs by binary, any other process succeeds.
 *
 * @param  array<string, string>  $versions
 */
function fakeVersions(array $versions): void
{
    Process::fake(function (PendingProcess $process) use ($versions) {
        $command = $process->command;

        if (is_array($command) && ($command[1] ?? null) === '--version' && isset($versions[$command[0]])) {
            return Process::result($versions[$command[0]]);
        }

        return Process::result();
    });
}

function engineOf(PendingBlender $pending): string
{
    $command = $pending->toArray();

    return $command[array_search('--engine', $command, true) + 1];
}

it('maps EEVEE to the identifier of the Blender version', function (string $version, string $expected) {
    foreach ([Engine::Eevee, Engine::EeveeNext, 'BLENDER_EEVEE', 'BLENDER_EEVEE_NEXT'] as $engine) {
        expect(Engine::identifierFor($engine, $version))->toBe($expected)
            ->and(engineOf(Blender::make()->usingVersion($version)->engine($engine)))->toBe($expected);
    }
})->with([
    ['3.6.5', 'BLENDER_EEVEE'],
    ['4.0', 'BLENDER_EEVEE'],
    ['4.1.1', 'BLENDER_EEVEE'],
    ['4.2', 'BLENDER_EEVEE_NEXT'],
    ['4.2.0', 'BLENDER_EEVEE_NEXT'],
    ['4.5.3', 'BLENDER_EEVEE_NEXT'],
    ['5.0', 'BLENDER_EEVEE'],
    ['5.0.1', 'BLENDER_EEVEE'],
    ['5.3', 'BLENDER_EEVEE'],
]);

it('leaves the other engines untouched', function () {
    expect(Engine::identifierFor(Engine::Cycles, '4.2.0'))->toBe('CYCLES')
        ->and(Engine::identifierFor('BLENDER_WORKBENCH', '5.0'))->toBe('BLENDER_WORKBENCH')
        ->and(Engine::isEevee('CYCLES'))->toBeFalse()
        ->and(Engine::isEevee(Engine::EeveeNext))->toBeTrue();
});

it('detects the version lazily, only for EEVEE', function () {
    fakeVersions(['blender' => 'Blender 4.5.1 LTS']);

    $cycles = Blender::open('/a.blend')->engine(Engine::Cycles);
    expect(engineOf($cycles))->toBe('CYCLES');
    $cycles->run();

    Process::assertDidntRun(versionProbe());

    $eevee = Blender::open('/a.blend')->engine(Engine::Eevee);

    Process::assertDidntRun(versionProbe());

    $eevee->run();

    Process::assertRanTimes(versionProbe(), 1);
    Process::assertRan(fn (PendingProcess $process): bool => in_array('BLENDER_EEVEE_NEXT', $process->command, true));
});

it('detects the version of the binary of the invocation', function () {
    fakeVersions(['blender' => 'Blender 4.2.3', '/opt/blender-5/blender' => 'Blender 5.0.0']);

    expect(engineOf(Blender::make()->engine(Engine::Eevee)))->toBe('BLENDER_EEVEE_NEXT')
        ->and(engineOf(Blender::make()->binary('/opt/blender-5/blender')->engine(Engine::EeveeNext)))->toBe('BLENDER_EEVEE');
});

it('accepts a version callback', function () {
    $pending = Blender::make()->binary('/opt/b')->usingVersion(fn (string $binary): string => $binary === '/opt/b' ? '3.6' : '4.2')->engine('BLENDER_EEVEE_NEXT');

    expect($pending->blenderVersion())->toBe('3.6')
        ->and(engineOf($pending))->toBe('BLENDER_EEVEE');
});

it('keeps the engine as given when the version cannot be detected', function () {
    Process::fake(['*' => Process::result(errorOutput: 'blender: command not found', exitCode: 127)]);

    expect(engineOf(Blender::make()->engine(Engine::Eevee)))->toBe('BLENDER_EEVEE')
        ->and(engineOf(Blender::make()->engine('BLENDER_EEVEE_NEXT')))->toBe('BLENDER_EEVEE_NEXT');
});

it('uses the fake version with Blender::fake()', function () {
    $fake = Blender::fake();

    Blender::open('/a.blend')->engine(Engine::Eevee)->run();
    $fake->fakeVersion('5.0.1');
    Blender::open('/b.blend')->engine(Engine::EeveeNext)->run();
    Blender::open('/c.blend')->usingVersion('4.1')->engine(Engine::EeveeNext)->run();

    $fake->assertRan(fn ($invocation): bool => $invocation->file() === '/a.blend' && in_array('BLENDER_EEVEE_NEXT', $invocation->command(), true));
    $fake->assertRan(fn ($invocation): bool => $invocation->file() === '/b.blend' && engineOf($invocation->pending()) === 'BLENDER_EEVEE');
    $fake->assertRan(fn ($invocation): bool => $invocation->file() === '/c.blend' && engineOf($invocation->pending()) === 'BLENDER_EEVEE');
});

it('caches the detected version', function () {
    Process::fake(['*' => Process::result('Blender 4.2.3')]);

    expect(Blender::version())->toBe('4.2.3')
        ->and(Blender::version())->toBe('4.2.3')
        ->and(Blender::available())->toBeTrue();

    engineOf(Blender::make()->engine(Engine::Eevee));

    Process::assertRanTimes(versionProbe(), 1);
});

it('caches the version of each binary separately', function () {
    fakeVersions(['blender' => 'Blender 4.2.3', 'blender5' => 'Blender 5.0.0']);

    expect(Blender::version())->toBe('4.2.3');

    config()->set('blender.binary', 'blender5');
    expect(app(Maize\Blender\Blender::class)->version())->toBe('5.0.0')
        ->and(app(Maize\Blender\Blender::class)->version())->toBe('5.0.0');

    config()->set('blender.binary', 'blender');
    expect(app(Maize\Blender\Blender::class)->version())->toBe('4.2.3');

    Process::assertRanTimes(versionProbe(), 1);
    Process::assertRanTimes(versionProbe('blender5'), 1);
});

it('flushes the version cache', function () {
    fakeVersions(['blender' => 'Blender 4.2.3', 'blender5' => 'Blender 5.0.0']);

    Blender::version();
    Blender::make()->binary('blender5')->blenderVersion();

    Blender::flushVersionCache('blender5');
    Blender::version();
    Blender::make()->binary('blender5')->blenderVersion();

    Process::assertRanTimes(versionProbe(), 1);
    Process::assertRanTimes(versionProbe('blender5'), 2);

    Blender::flushVersionCache();
    Blender::version();

    Process::assertRanTimes(versionProbe(), 2);
});

it('does not cache failures', function () {
    $outputs = [Process::result(exitCode: 127), Process::result('Blender 4.2.3')];

    Process::fake(['*' => function () use (&$outputs) {
        return array_shift($outputs);
    }]);

    expect(Blender::available())->toBeFalse()
        ->and(Blender::version())->toBe('4.2.3')
        ->and(Blender::version())->toBe('4.2.3');

    Process::assertRanTimes(versionProbe(), 2);
});

it('detects the version again when the binary changes', function () {
    $binary = temporaryDirectory().'/blender';
    file_put_contents($binary, '');
    touch($binary, time() - 60);

    Process::fake(['*' => Process::result('Blender 4.2.3')]);
    config()->set('blender.binary', $binary);

    Blender::version();
    Blender::version();

    Process::assertRanTimes(versionProbe($binary), 1);

    touch($binary, time());
    Blender::version();

    Process::assertRanTimes(versionProbe($binary), 2);
});

it('bypasses the cache with blender:info --fresh', function () {
    Process::fake(['*' => Process::result('Blender 4.2.3')]);

    $this->artisan('blender:info')->assertSuccessful();
    $this->artisan('blender:info')->assertSuccessful();

    Process::assertRanTimes(versionProbe(), 1);

    $this->artisan('blender:info', ['--fresh' => true])->expectsOutputToContain('4.2.3')->assertSuccessful();

    Process::assertRanTimes(versionProbe(), 2);
});

it('emits the EEVEE identifier of the real binary', function () {
    config()->set('blender.binary', env('BLENDER_BINARY', 'blender'));

    requiresBlender();

    $version = Blender::version();

    expect(engineOf(Blender::open('/a.blend')->engine(Engine::Eevee)))->toBe(Engine::identifierFor(Engine::Eevee, $version))
        ->and(engineOf(Blender::open('/a.blend')->engine(Engine::EeveeNext)))->toBe(Engine::identifierFor(Engine::Eevee, $version));

    if (version_compare($version, '4.2', '<')) {
        expect(engineOf(Blender::make()->engine(Engine::EeveeNext)))->toBe('BLENDER_EEVEE');
    }
});

it('maps EEVEE in the bundled Python helpers, for the thumbnails', function () {
    config()->set('blender.binary', env('BLENDER_BINARY', 'blender'));

    requiresBlender();

    // Selecting the engine needs no GPU, rendering with EEVEE does.
    $result = Blender::python(sprintf(
        'import sys; sys.path.insert(0, %s); import bpy, laravel_blender as lb; '
        .'bpy.context.scene.render.engine = lb.engine_identifier("BLENDER_EEVEE_NEXT"); lb.output(bpy.context.scene.render.engine)',
        json_encode(Blender::scriptsPath(), JSON_UNESCAPED_SLASHES),
    ))->factoryStartup()->run()->throw();

    expect($result->json())->toBe(Engine::identifierFor(Engine::Eevee, Blender::version()));
});
