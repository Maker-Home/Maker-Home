<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether the instructor applications are kept yet (docs/design.md EVT-41), and keeps
 * the answer once it is yes: a migration is never taken back, so the table stays. Until the migration
 * that adds it has run, no application exists, so a course's answer gives the caller none open, the queue
 * is empty and a merge moves nothing, and a server whose code is newer than its database still answers
 * its courses.
 */
final class InstructorApplicationTables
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
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasTable('instructor_applications');
        }

        return $this->found;
    }
}
