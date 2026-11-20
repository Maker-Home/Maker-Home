<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether an invoice and a payment keep their payer's legal name as it was when each
 * was written yet (docs/design.md MEM-13, PAY-5), and keeps the answer once it is yes: a migration is
 * never taken back, so the columns stay. Until the migration that adds them has run, an invoice and a
 * payment are written without the name and read with their payer's legal name as it is now, as they
 * were before, and the migration then fills each of them with that same name.
 */
final class PayerLegalNameColumns
{
    /** Whether the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether both columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $schema = $this->connections->connection()->getSchemaBuilder();
            $this->found = $schema->hasColumn('invoices', 'payer_legal_name') && $schema->hasColumn('payments', 'payer_legal_name');
        }

        return $this->found;
    }
}
