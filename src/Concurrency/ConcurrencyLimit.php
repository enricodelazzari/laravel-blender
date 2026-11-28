<?php

declare(strict_types=1);

namespace Maize\Blender\Concurrency;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Maize\Blender\Exceptions\ConcurrencyLimitReached;
use Maize\Blender\Exceptions\InvalidConfiguration;
use Maize\Blender\Support\ConfigValue;
use Throwable;

/**
 * How many Blender processes may run at the same time, across every PHP
 * process sharing the lock store (the `concurrency` config section).
 *
 * Without a limit (the default) processes run right away and the cache is never used.
 */
final readonly class ConcurrencyLimit
{
    /**
     * Seconds added to the process timeout to compute the default lock TTL.
     */
    public const int TTL_MARGIN = 60;

    /**
     * Lock TTL used when neither a TTL nor a process timeout is set.
     */
    public const int TTL_WITHOUT_TIMEOUT = 86400;

    public function __construct(
        public ?int $limit = null,
        public ?string $store = null,
        public int $wait = 600,
        public ?int $lockTtl = null,
        public bool $exclusive = false,
    ) {
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('The concurrency limit must be at least 1 (or null for no limit).');
        }

        if ($wait < 0) {
            throw new InvalidArgumentException('The seconds to wait for a free slot can not be negative.');
        }

        if ($lockTtl !== null && $lockTtl < 1) {
            throw new InvalidArgumentException('The lock TTL must be at least 1 second (or null).');
        }
    }

    /**
     * @param  array<string, mixed>  $config  The whole `blender` config.
     *
     * @throws InvalidConfiguration
     */
    public static function fromConfig(array $config): self
    {
        $section = $config['concurrency'] ?? [];

        if (! is_array($section)) {
            throw InvalidConfiguration::forKey('concurrency', 'an array', $section);
        }

        $values = [];

        foreach ($section as $key => $value) {
            $values["concurrency.{$key}"] = $value;
        }

        $limit = ConfigValue::nullableInt($values, 'concurrency.limit');
        $wait = ConfigValue::int($values, 'concurrency.wait', 600);
        $lockTtl = ConfigValue::nullableInt($values, 'concurrency.lock_ttl');

        if ($limit !== null && $limit < 1) {
            throw InvalidConfiguration::invalidValue('concurrency.limit', 'an integer greater than 0 or null', $limit);
        }

        $store = ConfigValue::nullableString($values, 'concurrency.store');

        if ($wait < 0) {
            throw InvalidConfiguration::invalidValue('concurrency.wait', 'a positive integer or 0', $wait);
        }

        if ($lockTtl !== null && $lockTtl < 1) {
            throw InvalidConfiguration::invalidValue('concurrency.lock_ttl', 'an integer greater than 0 or null', $lockTtl);
        }

        return new self(limit: $limit, store: $store, wait: $wait, lockTtl: $lockTtl);
    }

    public function withLimit(?int $limit): self
    {
        return new self($limit, $this->store, $this->wait, $this->lockTtl, $this->exclusive);
    }

    public function withWait(int $seconds): self
    {
        return new self($this->limit, $this->store, $seconds, $this->lockTtl, $this->exclusive);
    }

    public function withExclusive(bool $exclusive = true): self
    {
        return new self($this->limit, $this->store, $this->wait, $this->lockTtl, $exclusive);
    }

    /**
     * Whether processes need a slot to run.
     */
    public function enabled(): bool
    {
        return $this->limit !== null;
    }

    /**
     * Seconds after which a held slot expires: the configured TTL or,
     * by default, the process timeout plus a margin.
     */
    public function lockTtl(?int $timeout): int
    {
        if ($this->lockTtl !== null) {
            return $this->lockTtl;
        }

        if ($timeout === null || $timeout <= 0) {
            return self::TTL_WITHOUT_TIMEOUT;
        }

        return $timeout + self::TTL_MARGIN;
    }

    /**
     * Run the callback holding a slot, released when it returns or throws.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws ConcurrencyLimitReached
     */
    public function run(Closure $callback, ?int $timeout = null): mixed
    {
        $lease = $this->acquire($timeout);

        try {
            return $callback();
        } finally {
            $lease?->release();
        }
    }

    /**
     * Start a process holding a slot, released when the process ends (see {@see SlotReleasingProcess}).
     *
     * @param  Closure(): InvokedProcess  $callback
     *
     * @throws ConcurrencyLimitReached
     */
    public function start(Closure $callback, ?int $timeout = null): InvokedProcess
    {
        $lease = $this->acquire($timeout);

        if ($lease === null) {
            return $callback();
        }

        try {
            return new SlotReleasingProcess($callback(), $lease);
        } catch (Throwable $exception) {
            $lease->release();

            throw $exception;
        }
    }

    /**
     * Acquire a slot, or nothing when there is no limit.
     *
     * @throws ConcurrencyLimitReached
     */
    public function acquire(?int $timeout = null): ?SlotLease
    {
        if ($this->limit === null) {
            return null;
        }

        return (new SlotPool($this->locks(), $this->limit, $this->wait, $this->lockTtl($timeout)))->acquire($this->exclusive);
    }

    /**
     * @throws InvalidConfiguration When the cache store does not support atomic locks.
     */
    private function locks(): LockProvider
    {
        $store = Cache::store($this->store)->getStore();

        if (! $store instanceof LockProvider) {
            throw new InvalidConfiguration(sprintf(
                'The cache store [%s] used to limit concurrent Blender processes does not support atomic locks.',
                $this->store ?? 'default',
            ));
        }

        return $store;
    }
}
