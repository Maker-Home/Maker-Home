<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `event_time_entries` is there yet (docs/design.md INS-2), and keeps the answer
 * once it is yes: a migration is never taken back, so the table stays. Until the migration that adds it has
 * run, a meeting that is removed is removed as before, with no entries to take with it, so a server whose
 * code is newer than its database still changes a class's meetings.
 */
final class TimeEntriesTable
{
    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the table is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('event_time_entries');
        }

        return $this->found;
    }
}
