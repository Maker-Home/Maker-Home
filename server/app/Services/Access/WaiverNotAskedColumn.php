<?php

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether an access record keeps whether the waiver was not asked yet (docs/design.md
 * MIG-24), by asking for `access_records.waiver_not_asked`, and keeps the answer once it is yes: a migration
 * is never taken back, so the column stays. Until the migration has run, a record is written without it, so
 * a server whose code is newer than its database keeps answering checks.
 */
final class WaiverNotAskedColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('access_records', 'waiver_not_asked');
        }

        return $this->found;
    }
}
