<?php

declare(strict_types=1);

namespace App\Services\Programs;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `program_active_instructors` is there yet (docs/design.md CERT-11), and keeps
 * the answer once it is yes: a migration is never taken back, so the table stays. Until the migration that
 * adds it has run, everyone on a program's list is answered active and is told that the program or a class
 * of it needs a teacher, as before, and nothing is written to it, so a server whose code is newer than its
 * database still lists, adds and removes instructors, grants and imports certifications, and merges people.
 */
final class ProgramActiveInstructorsTable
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('program_active_instructors');
        }

        return $this->found;
    }
}
