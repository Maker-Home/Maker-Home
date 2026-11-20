<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `certifications` keeps whether a certification requires an identity check yet
 * (docs/design.md CERT-15), and keeps the answer once it is yes: a migration is never taken back, so the
 * column stays. Until the migration that adds it has run, no certification requires one: a certification
 * is made and changed without the column, and every grant is made as it was before, so a server whose
 * code is newer than its database keeps granting.
 */
final class IdentityCheckColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('certifications', 'requires_id_check');
        }

        return $this->found;
    }
}
