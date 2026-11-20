<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a piece of hardware keeps the types of credential it reads (docs/design.md
 * ACC-24), by asking for `hardware.credential_types`, and keeps the answer once it is yes: a migration is
 * never taken back, so the column stays. Until the migration has run, a piece is added without it and
 * reads the codes a camera reads, which the migration then gives it, and what it reads is not set, so a
 * server whose code is newer than its database keeps adding hardware and answering checks.
 */
final class CredentialTypesColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('hardware', 'credential_types');
        }

        return $this->found;
    }
}
