<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the database keeps the types of credential each piece of hardware reads (ACC-24), as the column
 * `hardware.credential_types`. The answer is kept once it is yes, since a database migration is never taken
 * back; while it is no, a piece is added without it and reads the codes a camera reads, so a server whose
 * code is newer than its database keeps adding hardware and answering checks.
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
