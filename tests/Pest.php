<?php

declare(strict_types=1);

use Maize\Blender\Blender;
use Maize\Blender\Tests\TestCase;
use Spatie\TemporaryDirectory\TemporaryDirectory;

uses(TestCase::class)->in(__DIR__);

/**
 * Integration tests need a real Blender binary: they are skipped when
 * it is not available (set BLENDER_BINARY to point to it).
 */
function requiresBlender(): void
{
    if (! app(Blender::class)->available()) {
        test()->markTestSkipped('Blender is not installed.');
    }
}

function temporaryDirectory(): string
{
    return (new TemporaryDirectory)
        ->name('laravel-blender-'.bin2hex(random_bytes(6)))
        ->create()
        ->path();
}
