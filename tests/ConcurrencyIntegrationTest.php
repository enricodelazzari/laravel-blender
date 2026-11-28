<?php

declare(strict_types=1);

use Maize\Blender\Concurrency\SlotReleasingProcess;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;
use Maize\Blender\Facades\Blender;

/*
 * These tests run the real Blender binary and are skipped when it is not installed.
 */

beforeEach(function () {
    config()->set('blender.timeout', 120);
    config()->set('cache.stores.blender-locks', ['driver' => 'file', 'path' => temporaryDirectory(), 'lock_path' => temporaryDirectory()]);
    config()->set('blender.concurrency', ['limit' => 1, 'store' => 'blender-locks', 'wait' => 1]);

    requiresBlender();
});

it('limits the number of real Blender processes running at the same time', function () {
    $first = Blender::python('import time; time.sleep(3); print("first done")')->start();

    expect($first)->toBeInstanceOf(SlotReleasingProcess::class);

    $startedAt = microtime(true);

    expect(fn () => Blender::python('print("second")')->start())->toThrow(ConcurrencyLimitReached::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(3.0)
        ->and($first->running())->toBeTrue();

    expect($first->wait()->output())->toContain('first done');

    $second = Blender::python('print("second done")')->start();

    expect($second->wait()->output())->toContain('second done')
        ->and(Blender::python('print("third done")')->run()->throw()->output())->toContain('third done');
});

it('runs real processes without a slot when asked to', function () {
    $first = Blender::python('import time; time.sleep(5)')->start();

    expect(Blender::python('print("unlimited")')->withoutConcurrencyLimit()->run()->throw()->output())->toContain('unlimited')
        ->and($first->running())->toBeTrue();

    $first->wait();
});
