<?php

declare(strict_types=1);

namespace Tests\Support\System;

use Illuminate\Cache\ArrayStore;

/**
 * A cache store held in memory that cannot be reached while it is told so: every read and write then
 * throws, as a cache on a database that is down does.
 */
final class FailingStore extends ArrayStore
{
    /** Whether it cannot be reached now. */
    public bool $failing = false;

    /**
     * Read one value.
     *
     * @param  string  $key  Its name; Laravel declares it with no type.
     */
    #[\Override]
    public function get(mixed $key): mixed
    {
        $this->check();

        return parent::get($key);
    }

    /**
     * Write one value.
     *
     * @param  string  $key  Its name; Laravel declares it with no type.
     * @param  string|int|bool  $value  The value; Laravel declares it with no type.
     * @param  int  $seconds  How long it is kept; Laravel declares it with no type.
     */
    #[\Override]
    public function put(mixed $key, mixed $value, mixed $seconds): bool
    {
        $this->check();

        return parent::put($key, $value, $seconds);
    }

    /**
     * Add to a number.
     *
     * @param  string  $key  Its name; Laravel declares it with no type.
     * @param  int  $value  How much; Laravel declares it with no type.
     */
    #[\Override]
    public function increment(mixed $key, mixed $value = 1): int
    {
        $this->check();

        return parent::increment($key, $value);
    }

    /**
     * Forget one value.
     *
     * @param  string  $key  Its name; Laravel declares it with no type.
     */
    #[\Override]
    public function forget(mixed $key): bool
    {
        $this->check();

        return parent::forget($key);
    }

    /**
     * Throw while it cannot be reached.
     *
     * @throws \RuntimeException While it is failing.
     */
    private function check(): void
    {
        if ($this->failing) {
            throw new \RuntimeException('The cache cannot be reached.');
        }
    }
}
