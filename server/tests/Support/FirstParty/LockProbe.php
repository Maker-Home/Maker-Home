<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Session\SessionManager;

/**
 * Tries the lock a browser's session is held by, as a second call on the same handle would take it: in
 * the cache store the session configuration names, under `session:` and the handle. A lock it gets is
 * let go at once.
 */
final readonly class LockProbe
{
    /**
     * @param  SessionManager  $sessions  Names the store the lock is kept in.
     * @param  CacheFactory  $cache  The cache.
     */
    public function __construct(
        private SessionManager $sessions,
        private CacheFactory $cache,
    ) {}

    /**
     * Whether nothing holds the lock on a handle's session now.
     *
     * @param  string  $handle  The handle.
     *
     * @throws \LogicException When the store keeps no locks.
     */
    public function isFree(string $handle): bool
    {
        $store = $this->cache->store($this->sessions->blockDriver())->getStore();
        if (! $store instanceof LockProvider) {
            throw new \LogicException('The store a browser\'s session is locked in keeps locks.');
        }
        $lock = $store->lock('session:'.$handle, 10);
        if (! $lock->get()) {
            return false;
        }
        $lock->release();

        return true;
    }
}
