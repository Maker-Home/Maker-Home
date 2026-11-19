<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Enums\WorkingTable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether the claims of the people told to sign an agreement again are there yet
 * (docs/design.md AGR-3), and keeps the answer once it is yes: a migration is never taken back, so the
 * table stays. Until the migration that makes it has run, the job that tells them finds nobody, and a
 * merge has no claim to move, so a server whose code is newer than its database keeps running.
 */
final class AgreementAnnouncementsTable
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
            $this->found = $this->database->getSchemaBuilder()->hasTable(WorkingTable::AgreementAnnouncements->value);
        }

        return $this->found;
    }
}
