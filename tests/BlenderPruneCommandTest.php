<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Maize\Blender\Storage\Workspace;

beforeEach(function () {
    $this->temporary = temporaryDirectory();

    config()->set('blender.temporary_directory', $this->temporary);

    $this->workspace = function (string $name, int $ageInHours): string {
        $path = $this->temporary.DIRECTORY_SEPARATOR.$name;

        mkdir($path.DIRECTORY_SEPARATOR.'input', 0777, true);
        file_put_contents($path.DIRECTORY_SEPARATOR.'input'.DIRECTORY_SEPARATOR.'model.fbx', 'fbx');
        touch($path, time() - $ageInHours * 3600);

        return $path;
    };
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->temporary));

it('deletes leftover workspaces older than the given hours', function () {
    $old = ($this->workspace)('blender-'.str_repeat('a', 20), 30);
    $recent = ($this->workspace)('blender-'.str_repeat('b', 20), 2);

    $this->artisan('blender:prune')
        ->expectsOutputToContain('Deleted 1 temporary workspace')
        ->assertSuccessful();

    expect($old)->not->toBeDirectory()
        ->and($recent)->toBeDirectory();

    $this->artisan('blender:prune', ['--hours' => 1])->assertSuccessful();

    expect($recent)->not->toBeDirectory();
});

it('never touches directories it did not create', function () {
    $other = ($this->workspace)('blender-cache', 100);
    $similar = ($this->workspace)('blender-'.str_repeat('z', 20), 100);
    $unrelated = ($this->workspace)('something-else', 100);

    $this->artisan('blender:prune', ['--hours' => 0])->assertSuccessful();

    expect($other)->toBeDirectory()
        ->and($similar)->toBeDirectory()
        ->and($unrelated)->toBeDirectory();
});

it('only lists the workspaces with --dry-run', function () {
    $old = ($this->workspace)('blender-'.str_repeat('c', 20), 30);

    $this->artisan('blender:prune', ['--dry-run' => true])
        ->expectsOutputToContain('Found 1 temporary workspace')
        ->assertSuccessful();

    expect($old)->toBeDirectory();
});

it('works when the temporary directory does not exist', function () {
    config()->set('blender.temporary_directory', $this->temporary.DIRECTORY_SEPARATOR.'missing');

    $this->artisan('blender:prune')
        ->expectsOutputToContain('Deleted 0 temporary workspaces')
        ->assertSuccessful();
});

it('rejects an invalid number of hours', function () {
    $this->artisan('blender:prune', ['--hours' => 'abc'])->assertExitCode(2);
});

it('creates workspaces that the command recognizes', function () {
    $workspace = new Workspace($this->temporary);

    touch($workspace->root(), time() - 48 * 3600);

    $this->artisan('blender:prune')->expectsOutputToContain('Deleted 1 temporary workspace')->assertSuccessful();

    expect($workspace->root())->not->toBeDirectory();
});
