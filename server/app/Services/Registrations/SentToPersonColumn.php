<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the database holds the column that keeps the person a signature request's emailed link went to
 * (AGR-6, SEC-32), and the columns that name its person and its agreement (MEM-22); each answer is kept once
 * it is yes, since a migration is never taken back and a column stays. Without the first, a merge moves the
 * maker of a request alone and the email way is not offered. Without the second, a check-in's request is
 * made without them and a merge does not move its person.
 */
final class SentToPersonColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /** Whether the columns of the person and the agreement were found. */
    private bool $subjectFound = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each
     *                                                    call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the column is there, asked of the database until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('signature_requests', 'sent_to_person_id');
        }

        return $this->found;
    }

    /**
     * Whether the columns of a request's person and agreement are there, asked of the database until found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function subjectIsThere(): bool
    {
        if (! $this->subjectFound) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $this->subjectFound = $this->connections->connection()->getSchemaBuilder()->hasColumn('signature_requests', 'person_id');
        }

        return $this->subjectFound;
    }
}
