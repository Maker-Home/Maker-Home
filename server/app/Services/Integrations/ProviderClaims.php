<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\ConnectionInterface;

/**
 * Where a provider's claims are taken (docs/design.md SEC-45, INT-6, AUD-1): Laravel's atomic locks, on a
 * store whose writes neither wait for the request's transaction nor are undone by it. In production that
 * is the cache's lock table on a database connection of its own, so a claim taken inside the door's
 * transaction stands at once for every other process, and stands though the transaction rolls back; on
 * the array store of a test run it is the store's own locks. A claim is never given back: it runs out.
 */
final readonly class ProviderClaims
{
    /** The front of each claim's key. */
    private const string PREFIX = 'providerClaim.';

    /**
     * @param  LockProvider  $locks  The store whose locks are the claims.
     */
    public function __construct(private LockProvider $locks) {}

    /**
     * The claims on the cache's lock table, written on a connection of their own.
     *
     * @param  ConnectionInterface  $connection  A connection no request's transaction is open on.
     * @param  string  $prefix  The cache's prefix.
     */
    public static function onConnectionOfTheirOwn(ConnectionInterface $connection, string $prefix): self
    {
        return new self(new DatabaseStore($connection, 'cache', $prefix, 'cache_locks'));
    }

    /**
     * Claim a key for a time: true when it was free and is now the caller's, false while another holds it.
     *
     * @param  string  $key  The key, already the provider's own.
     * @param  int  $seconds  How long the claim stands.
     */
    public function claim(string $key, int $seconds): bool
    {
        return $this->locks->lock(self::PREFIX.$key, $seconds)->get();
    }
}
