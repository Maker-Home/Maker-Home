<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;

/**
 * The cache a second-factor count keeps its waits in, as two requests at once leave it: no wait is seen
 * when an answer looks, the wait is claimed by another answer when this one tries to claim it, and a right
 * answer of a third clears the count in that moment. So the branch that gives a refused answer's place
 * back runs, in order, with the count already cleared beneath it.
 */
final class ClearedBetween extends Repository
{
    /** What a wait's key begins with. */
    private const string WAIT = 'secondFactor.wait.';

    /**
     * @param  Store  $store  Where everything else is kept.
     * @param  RateLimiter  $limiter  The limiter whose count is cleared.
     * @param  string  $countKey  The count's key.
     */
    public function __construct(Store $store, private readonly RateLimiter $limiter, private readonly string $countKey)
    {
        parent::__construct($store);
    }

    /**
     * No wait is seen; anything else as kept.
     *
     * @param  array<array-key, mixed>|string  $key  The key; Laravel declares it with no type.
     * @param  int|string|null  $default  What to answer when nothing is kept.
     */
    #[\Override]
    public function get(mixed $key, mixed $default = null): mixed
    {
        return is_string($key) && str_starts_with($key, self::WAIT) ? $default : parent::get($key, $default);
    }

    /**
     * A wait is found claimed already, the count being cleared meanwhile; anything else as kept.
     *
     * @param  string  $key  The key; Laravel declares it with no type.
     * @param  int|string|bool  $value  The value: a count, its timer or a wait's end.
     * @param  \DateTimeInterface|\DateInterval|int|null  $ttl  How long it is kept; Laravel declares it with no type.
     */
    #[\Override]
    public function add(mixed $key, mixed $value, mixed $ttl = null): bool
    {
        if (str_starts_with($key, self::WAIT)) {
            $this->limiter->clear($this->countKey);

            return false;
        }

        return parent::add($key, $value, $ttl);
    }
}
