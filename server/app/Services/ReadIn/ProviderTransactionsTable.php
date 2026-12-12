<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `provider_transactions` is there yet (docs/design.md PAY-14), and keeps the
 * answer once it is yes: a migration is never taken back, so the table stays. Until the migration that adds
 * it has run, the reading of the payment companies' transactions reads nothing, so a server whose code is
 * newer than its database runs its other reads as ever.
 */
final class ProviderTransactionsTable
{
    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the table is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('provider_transactions');
        }

        return $this->found;
    }
}
