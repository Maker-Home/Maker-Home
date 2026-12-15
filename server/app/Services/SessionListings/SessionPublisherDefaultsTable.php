<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `session_publisher_defaults` is there yet (docs/design.md EVT-38), and keeps the
 * answer once it is yes: a migration is never taken back, so the table stays. Until the migration that adds
 * it has run, every place posts every type of session, as before, so a server whose code is newer than its
 * database still lists the places, posts sessions and answers what an admin reads of one.
 */
final class SessionPublisherDefaultsTable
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('session_publisher_defaults');
        }

        return $this->found;
    }
}
