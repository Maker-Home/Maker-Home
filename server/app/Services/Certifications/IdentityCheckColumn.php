<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether `certifications` keeps whether a certification requires an identity check yet
 * (docs/design.md CERT-15), and keeps the answer once it is yes: a migration is never taken back, so the
 * column stays. Until the migration that adds it has run, no certification requires one: a certification
 * is made and changed without the column, every grant is made as it was before, and every roster has no
 * identity check step, so a server whose code is newer than its database keeps granting.
 */
final class IdentityCheckColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasColumn('certifications', 'requires_id_check');
        }

        return $this->found;
    }
}
