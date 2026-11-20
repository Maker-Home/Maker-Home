<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether the no-shows' records are there yet (docs/design.md EVT-21): the table of
 * blocks, which the migration that adds the registration's no-show columns makes, and keeps the answer
 * once it is yes: a migration is never taken back, so the table stays. Until that migration has run,
 * nobody has a no-show on the ladder, no block holds, nothing is settled and a merge moves nothing of
 * them, so a server whose code is newer than its database keeps taking attendance and merging people.
 */
final class NoShowsTable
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('registration_blocks');
        }

        return $this->found;
    }
}
