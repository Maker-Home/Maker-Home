<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether `grace_extensions` is there yet (docs/design.md PAY-26), and keeps the answer
 * once it is yes: a migration is never taken back, so the table stays. Until the migration that adds it
 * has run, no membership has an extension, so standing reads the plan's grace alone, as before, and a
 * server whose code is newer than its database still answers standing, access and every list of people.
 */
final class GraceExtensionsTable
{
    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the table is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasTable('grace_extensions');
        }

        return $this->found;
    }
}
