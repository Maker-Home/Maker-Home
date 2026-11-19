<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether a registration keeps the integration key that registered it yet
 * (docs/design.md EVT-3, API-22), and keeps the answer once it is yes: a migration is never taken back, so
 * the column stays. Until the migration that adds it has run, a key alone registers nobody, and a person's
 * registration is written as before, with no word of a key.
 */
final class RegisteredByKeyColumn
{
    /** Whether the column was found. */
    private bool $found = false;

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
            $this->found = $this->database->getSchemaBuilder()->hasColumn('event_registrations', 'registered_by_integration_key_id');
        }

        return $this->found;
    }
}
