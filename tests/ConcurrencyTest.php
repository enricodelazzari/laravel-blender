<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Maize\Blender\Concurrency\ConcurrencyLimit;
use Maize\Blender\Concurrency\SlotPool;
use Maize\Blender\Concurrency\SlotReleasingProcess;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;
use Maize\Blender\Exceptions\InvalidArgument;
use Maize\Blender\Exceptions\InvalidConfiguration;
use Maize\Blender\Facades\Blender;

beforeEach(function () {
    config()->set('blender.binary', '/opt/blender/blender');
    config()->set('blender.timeout', 600);
    config()->set('blender.concurrency', ['limit' => 1, 'store' => 'array', 'wait' => 2]);

    Carbon::setTestNow('2026-01-01 00:00:00');
    Sleep::fake(syncWithCarbon: true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Whether the given slot (or the exclusive gate) is currently held by someone.
 */
function slotIsHeld(int|string $slot): bool
{
    $lock = Cache::store('array')->lock(is_int($slot) ? SlotPool::SLOT_LOCK.$slot : $slot, 10);

    if ($lock->get() === true) {
        $lock->release();

        return false;
    }

    return true;
}

/**
 * Take a slot as another process would.
 */
function holdSlot(int|string $slot, int $seconds = 3600): Lock
{
    $lock = Cache::store('array')->lock(is_int($slot) ? SlotPool::SLOT_LOCK.$slot : $slot, $seconds);

    expect($lock->get())->toBeTrue();

    return $lock;
}

it('does not limit nor touch the cache by default', function () {
    config()->set('blender.concurrency', ['limit' => null]);
    Cache::spy();
    Process::fake();

    Blender::make()->run();
    Blender::make()->exclusive()->run();
    Blender::make()->start()->wait();

    Process::assertRanTimes(fn () => true, 3);
    Cache::shouldNotHaveReceived('store');
    Sleep::assertNeverSlept();
});

it('runs without a concurrency section in the config', function () {
    config()->set('blender', ['binary' => '/opt/blender/blender']);
    Process::fake();

    expect(Blender::make()->concurrency()->enabled())->toBeFalse()
        ->and(Blender::make()->run()->successful())->toBeTrue();
});

it('holds a slot while the process runs and releases it after a success', function () {
    Process::fake(function () {
        expect(slotIsHeld(0))->toBeTrue();

        return Process::result('ok');
    });

    expect(Blender::make()->run()->output())->toContain('ok')
        ->and(slotIsHeld(0))->toBeFalse();

    Sleep::assertNeverSlept();
});

it('releases the slot after a failed result', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);

    expect(Blender::make()->run()->failed())->toBeTrue()
        ->and(slotIsHeld(0))->toBeFalse();
});

it('releases the slot when the process throws', function () {
    Process::fake(fn () => throw new RuntimeException('boom'));

    expect(fn () => Blender::make()->run())->toThrow(RuntimeException::class, 'boom')
        ->and(slotIsHeld(0))->toBeFalse();
});

it('waits for a free slot and then throws', function () {
    Process::fake();
    holdSlot(0);

    expect(fn () => Blender::make()->run())->toThrow(
        ConcurrencyLimitReached::class,
        'all the 1 slots were still in use after waiting 2 seconds',
    );

    Process::assertNothingRan();
    Sleep::assertSleptTimes(8);
    Sleep::assertSequence(array_fill(0, 8, Sleep::for(SlotPool::POLL_INTERVAL)->milliseconds()));
});

it('ends the wait even when sleeping is faked without moving the clock', function () {
    Sleep::fake();
    Process::fake();
    holdSlot(0);

    expect(fn () => Blender::make()->run())->toThrow(ConcurrencyLimitReached::class);

    Sleep::assertSleptTimes(8);
});

it('runs as soon as a slot is released', function () {
    Process::fake();
    $lock = holdSlot(0);

    $sleeps = 0;

    Sleep::whenFakingSleep(function () use ($lock, &$sleeps) {
        if (++$sleeps === 3) {
            $lock->release();
        }
    });

    expect(Blender::make()->run()->successful())->toBeTrue();

    Process::assertRanTimes(fn () => true, 1);
    Sleep::assertSleptTimes(3);
});

it('takes any free slot', function () {
    config()->set('blender.concurrency.limit', 3);
    holdSlot(0);
    holdSlot(2);

    Process::fake(function () {
        expect(slotIsHeld(1))->toBeTrue();

        return Process::result();
    });

    Blender::make()->run();

    expect(slotIsHeld(1))->toBeFalse();
});

it('tries only once when the wait is 0', function () {
    Process::fake();
    holdSlot(0);

    expect(fn () => Blender::make()->waitForSlot(0)->run())->toThrow(ConcurrencyLimitReached::class, 'after waiting 0 seconds');

    Sleep::assertNeverSlept();
});

it('can skip or override the limit per invocation', function () {
    config()->set('blender.concurrency.limit', null);
    Process::fake();
    holdSlot(0);

    expect(Blender::make()->run()->successful())->toBeTrue()
        ->and(fn () => Blender::make()->concurrencyLimit(1)->waitForSlot(1)->run())->toThrow(ConcurrencyLimitReached::class)
        ->and(Blender::make()->concurrencyLimit(2)->run()->successful())->toBeTrue()
        ->and(Blender::make()->concurrencyLimit(1)->withoutConcurrencyLimit()->run()->successful())->toBeTrue();
});

it('builds the command before waiting for a slot', function () {
    Process::fake();
    holdSlot(0);

    expect(fn () => Blender::make()->withOptions("a\0b")->run())->toThrow(InvalidArgument::class);

    Sleep::assertNeverSlept();
});

it('holds every slot and the gate for an exclusive process', function () {
    config()->set('blender.concurrency.limit', 3);

    Process::fake(function () {
        expect(slotIsHeld(0))->toBeTrue()
            ->and(slotIsHeld(1))->toBeTrue()
            ->and(slotIsHeld(2))->toBeTrue()
            ->and(slotIsHeld(SlotPool::EXCLUSIVE_LOCK))->toBeTrue();

        return Process::result();
    });

    Blender::make()->exclusive()->run();

    expect(slotIsHeld(0))->toBeFalse()
        ->and(slotIsHeld(1))->toBeFalse()
        ->and(slotIsHeld(2))->toBeFalse()
        ->and(slotIsHeld(SlotPool::EXCLUSIVE_LOCK))->toBeFalse();
});

it('waits for the running processes before an exclusive one and releases what it took on timeout', function () {
    config()->set('blender.concurrency.limit', 2);
    Process::fake();
    holdSlot(1);

    expect(fn () => Blender::make()->exclusive()->run())->toThrow(
        ConcurrencyLimitReached::class,
        'Unable to run an exclusive Blender process',
    );

    Process::assertNothingRan();

    expect(slotIsHeld(0))->toBeFalse()
        ->and(slotIsHeld(1))->toBeTrue()
        ->and(slotIsHeld(SlotPool::EXCLUSIVE_LOCK))->toBeFalse();
});

it('does not start normal processes while an exclusive one runs or waits', function () {
    config()->set('blender.concurrency.limit', 2);
    Process::fake();
    holdSlot(SlotPool::EXCLUSIVE_LOCK);

    expect(fn () => Blender::make()->run())->toThrow(ConcurrencyLimitReached::class);

    Process::assertNothingRan();

    expect(slotIsHeld(0))->toBeFalse()
        ->and(slotIsHeld(1))->toBeFalse();
});

it('does not run two exclusive processes at the same time', function () {
    config()->set('blender.concurrency.limit', 2);
    Process::fake();
    holdSlot(SlotPool::EXCLUSIVE_LOCK);

    expect(fn () => Blender::make()->exclusive()->run())->toThrow(ConcurrencyLimitReached::class, 'exclusive');
});

it('holds the slot of a started process until it finishes', function () {
    Process::fake(['*' => Process::describe()->output('done')->iterations(2)]);

    $process = Blender::make()->start();

    expect($process)->toBeInstanceOf(SlotReleasingProcess::class)
        ->and(slotIsHeld(0))->toBeTrue()
        ->and(fn () => Blender::make()->waitForSlot(0)->start())->toThrow(ConcurrencyLimitReached::class)
        ->and($process->wait()->output())->toContain('done')
        ->and(slotIsHeld(0))->toBeFalse();
});

it('releases the slot of a started process once it is not running anymore', function () {
    Process::fake(['*' => Process::describe()->iterations(2)]);

    $process = Blender::make()->start();

    while ($process->running()) {
        expect(slotIsHeld(0))->toBeTrue();
    }

    expect(slotIsHeld(0))->toBeFalse();
});

it('releases the slot of a started process when it is stopped or destroyed', function () {
    Process::fake(['*' => Process::describe()->iterations(100)]);

    $process = Blender::make()->start();
    $process->signal(15);
    expect(slotIsHeld(0))->toBeTrue();

    $process->stop();
    expect(slotIsHeld(0))->toBeFalse();

    $process = Blender::make()->start();
    expect(slotIsHeld(0))->toBeTrue();

    unset($process);
    expect(slotIsHeld(0))->toBeFalse();
});

it('releases the slot when the process can not be started', function () {
    Process::fake(fn () => throw new RuntimeException('cannot start'));

    expect(fn () => Blender::make()->start())->toThrow(RuntimeException::class, 'cannot start')
        ->and(slotIsHeld(0))->toBeFalse();
});

it('frees the slot of a process that never released it after the lock TTL', function () {
    Process::fake(['*' => Process::describe()->iterations(100)]);

    $process = Blender::make()->timeout(100)->start();

    Carbon::setTestNow(Carbon::now()->addSeconds(100 + ConcurrencyLimit::TTL_MARGIN - 1));
    expect(slotIsHeld(0))->toBeTrue();

    Carbon::setTestNow(Carbon::now()->addSeconds(2));
    expect(slotIsHeld(0))->toBeFalse();

    // A slot taken over after the TTL is not released by its previous owner.
    $other = holdSlot(0);
    $process->releaseSlot();

    expect(slotIsHeld(0))->toBeTrue()
        ->and($other->release())->toBeTrue();
});

it('computes the lock TTL', function () {
    $limit = new ConcurrencyLimit(limit: 1);

    expect($limit->lockTtl(600))->toBe(660)
        ->and($limit->lockTtl(null))->toBe(ConcurrencyLimit::TTL_WITHOUT_TIMEOUT)
        ->and($limit->lockTtl(0))->toBe(ConcurrencyLimit::TTL_WITHOUT_TIMEOUT)
        ->and((new ConcurrencyLimit(limit: 1, lockTtl: 30))->lockTtl(600))->toBe(30);
});

it('uses the configured lock TTL', function () {
    config()->set('blender.concurrency.lock_ttl', '30');
    Process::fake(['*' => Process::describe()->iterations(100)]);

    $process = Blender::make()->start();

    Carbon::setTestNow(Carbon::now()->addSeconds(31));

    expect(slotIsHeld(0))->toBeFalse();

    $process->releaseSlot();
});

it('reads the configuration from strings', function () {
    config()->set('blender.concurrency', ['limit' => '3', 'store' => 'file', 'wait' => '15', 'lock_ttl' => '']);

    $limit = Blender::make()->concurrency();

    expect($limit->limit)->toBe(3)
        ->and($limit->store)->toBe('file')
        ->and($limit->wait)->toBe(15)
        ->and($limit->lockTtl)->toBeNull()
        ->and($limit->exclusive)->toBeFalse();
});

it('validates the configuration', function (mixed $concurrency, string $message) {
    config()->set('blender.concurrency', $concurrency);

    expect(fn () => Blender::make())->toThrow(InvalidConfiguration::class, $message);
})->with([
    'not an array' => ['yes', '[concurrency] must be an array, string given'],
    'limit type' => [['limit' => 'two'], '[concurrency.limit] must be an integer or null, string given'],
    'limit zero' => [['limit' => 0], '[concurrency.limit] must be an integer greater than 0 or null, [0] given'],
    'store type' => [['store' => 1], '[concurrency.store] must be a string or null, int given'],
    'wait type' => [['wait' => 1.5], '[concurrency.wait] must be an integer or null, float given'],
    'wait negative' => [['wait' => -1], '[concurrency.wait] must be a positive integer or 0, [-1] given'],
    'lock_ttl' => [['lock_ttl' => '-5'], '[concurrency.lock_ttl] must be an integer greater than 0 or null, [-5] given'],
]);

it('validates the per invocation settings', function () {
    expect(fn () => Blender::make()->concurrencyLimit(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Blender::make()->waitForSlot(-1))->toThrow(InvalidArgumentException::class);
});

it('requires a cache store supporting locks', function () {
    Cache::extend('no-locks', fn () => Cache::repository(Mockery::mock(Store::class)));
    config()->set('cache.stores.no-locks', ['driver' => 'no-locks']);
    config()->set('blender.concurrency.store', 'no-locks');
    Process::fake();

    expect(fn () => Blender::make()->run())->toThrow(InvalidConfiguration::class, 'The cache store [no-locks] used to limit concurrent Blender processes does not support atomic locks.');

    Process::assertNothingRan();
});

it('never takes a slot with the fake', function () {
    Cache::spy();
    $fake = Blender::fake();

    Blender::make()->run();
    Blender::make()->exclusive()->start()->wait();

    Cache::shouldNotHaveReceived('store');
    expect($fake->recorded())->toHaveCount(2)
        ->and($fake->recorded()[1]->pending()->concurrency()->exclusive)->toBeTrue()
        ->and($fake->recorded()[1]->pending()->concurrency()->limit)->toBe(1);
});
