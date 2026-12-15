<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether the instructor applications are kept yet (docs/design.md EVT-41), and keeps
 * the answer once it is yes: a migration is never taken back, so the table stays. Until the migration
 * that adds it has run, no application exists, so a program's answer gives the caller none open, the list
 * is empty and a merge moves nothing, and a server whose code is newer than its database still answers
 * its programs.
 */
final class InstructorApplicationTables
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
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('instructor_applications');
        }

        return $this->found;
    }
}
