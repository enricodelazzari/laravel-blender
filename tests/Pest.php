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
    if (app(Blender::class)->available()) {
        return;
    }

    // In the CI integration jobs a missing Blender must fail the build instead of skipping silently.
    if (getenv('BLENDER_REQUIRED')) {
        test()->fail('Blender is required (BLENDER_REQUIRED is set) but ['.config('blender.binary').'] can not be executed.');
    }

    test()->markTestSkipped('Blender is not installed.');
}

function temporaryDirectory(): string
{
    return (new TemporaryDirectory)
        ->name('laravel-blender-'.bin2hex(random_bytes(6)))
        ->create()
        ->path();
}

/**
 * Normalize directory separators, so that paths reported by Blender can be compared on Windows too.
 *
 * @param  string|array<int, string>  $path
 * @return string|array<int, string>
 */
function slashes(string|array $path): string|array
{
    return str_replace('\\', '/', $path);
}

/**
 * Decode the arguments of a generated `laravel_blender` Python step of a command
 * (e.g. "apply_render_settings"), or null when the command has no such step.
 *
 * @param  array<int, string>  $command
 * @return array<string, mixed>|null
 */
function generatedStep(array $command, string $function): ?array
{
    foreach ($command as $argument) {
        if (str_contains($argument, "lb.{$function}(") && preg_match('/lb\.decode\("([A-Za-z0-9+\/=]+)"\)/', $argument, $matches) === 1) {
            return json_decode(base64_decode($matches[1]), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    return null;
}
