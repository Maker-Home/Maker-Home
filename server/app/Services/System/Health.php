<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\System\HealthStatus;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the server can do its work, for the health address (docs/design.md OPS-4): the database
 * answers a statement. What failed is not said: the address is public, and the log has the reason.
 *
 * Not yet true of a database that is down: the API layer's steps before the operation (the blocked
 * address, the settings, the rate limit's store and the transaction) need the database, so such a
 * request fails before it reaches here and is answered as an unexpected failure. Whether the health
 * address is answered without those steps, or the failing answer is taken out of the contract, is the
 * project lead's to decide; until then this answers failing only for a database that fails between
 * those steps and this statement.
 */
final readonly class Health
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * The server's health now.
     */
    public function status(): HealthStatus
    {
        try {
            $this->connections->connection()->select('SELECT 1');
        } catch (\Throwable) {
            return HealthStatus::Failing;
        }

        return HealthStatus::Ok;
    }
}
