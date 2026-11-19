<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether a signature request keeps the person its emailed link went to yet
 * (docs/design.md AGR-6, SEC-32), and whether it names its person and its agreement yet (MEM-22), and keeps
 * each answer once it is yes: a migration is never taken back, so a column stays. Until the migration that
 * adds the first has run, a merge moves the maker of a request alone, as it did before, and the email way
 * is not offered. Until the migration that adds the second has run, a check-in's request is made without
 * them and a merge does not move its person.
 */
final class SentToPersonColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /** Whether the columns of the person and the agreement were found. */
    private bool $subjectFound = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasColumn('signature_requests', 'sent_to_person_id');
        }

        return $this->found;
    }

    /**
     * Whether a request names its person and its agreement yet, asked until the columns are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function subjectIsThere(): bool
    {
        if (! $this->subjectFound) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $this->subjectFound = $this->database->getSchemaBuilder()->hasColumn('signature_requests', 'person_id');
        }

        return $this->subjectFound;
    }
}
