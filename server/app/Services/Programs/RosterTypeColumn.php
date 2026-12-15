<?php

declare(strict_types=1);

namespace App\Services\Programs;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a program keeps its roster type yet (docs/design.md EVT-1), by asking for
 * `programs.roster_type`, and keeps the answer once it is yes: a migration is never taken back, so the
 * column stays. Until the migration has run, a program is made and changed without its roster type, and
 * every program reads as the standard roster, so a server whose code is newer than its database keeps
 * making and changing programs.
 */
final class RosterTypeColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('programs', 'roster_type');
        }

        return $this->found;
    }
}
