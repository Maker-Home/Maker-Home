<?php

declare(strict_types=1);

namespace App\Services\Programs;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `program_pictures` is there yet (docs/design.md EVT-1, EVT-38), and keeps the
 * answer once it is yes: a migration is never taken back, so the table stays. Until the migration that adds
 * it has run, no program has a picture, and so no class shows one, so a server whose code is newer than its
 * database still answers the programs, the calendar and the events an admin reads.
 */
final class ProgramPicturesTable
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('program_pictures');
        }

        return $this->found;
    }
}
