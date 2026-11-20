<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a refund order keeps whether its money becomes credit where it fails yet
 * (docs/design.md EVT-7, PAY-10), and keeps the answer once it is yes: a migration is never taken back, so
 * the column stays. Until the migration that adds it has run, an order is written without it, and a refund
 * that fails gives no credit, as before, so a server whose code is newer than its database keeps ordering
 * refunds.
 */
final class RefundCreditOnFailureColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('refund_orders', 'credit_on_failure');
        }

        return $this->found;
    }
}
