<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a document keeps whether it must be signed yet (docs/design.md CNT-7; docs/codingStandards.md,
 * Code survives a pending migration), by asking for `documents.signing`, which the same migration adds with the
 * terms and a version's day to sign again by, and keeps the answer once it is yes: a migration is never taken
 * back, so the column stays. Until the migration has run, no document must be signed: each answers that it need
 * not, the list kept to the documents that must be signed keeps none, signing is not set, and a day to sign again
 * by is refused, so a server whose code is newer than its database keeps working as before.
 */
final class DocumentSigningColumns
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('documents', 'signing');
        }

        return $this->found;
    }
}
