<?php

declare(strict_types=1);

namespace App\Services\Courses;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether `course_active_instructors` is there yet (docs/design.md CERT-11), and keeps
 * the answer once it is yes: a migration is never taken back, so the table stays. Until the migration that
 * adds it has run, everyone on a course's list is answered active and is told that the course or a class
 * of it needs a teacher, as before, and nothing is written to it, so a server whose code is newer than its
 * database still lists, adds and removes instructors, grants and imports certifications, and merges people.
 */
final class CourseActiveInstructorsTable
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
            $this->found = $this->database->getSchemaBuilder()->hasTable('course_active_instructors');
        }

        return $this->found;
    }
}
