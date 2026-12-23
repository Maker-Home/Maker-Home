<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a purchase of seats and a registration have the column that keeps the walk-in
 * code they were made with (EVT-40), and keeps the answer once it is yes: a migration is never taken back,
 * so the columns stay. While the migration that adds them has not run, no code exists, so a registration
 * and a purchase are written without the column and read as made without a code, and a server whose code
 * is newer than its database keeps registering people.
 */
final class WalkInCodeColumns
{
    /** Whether the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at
     *                                                    each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether both columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $schema = $this->connections->connection()->getSchemaBuilder();
            $this->found = $schema->hasColumn('registrations', 'walk_in_code_id') && $schema->hasColumn('session_purchases', 'walk_in_code_id');
        }

        return $this->found;
    }
}
