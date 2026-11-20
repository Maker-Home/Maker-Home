<?php

declare(strict_types=1);

namespace App\Services\People;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a person keeps the age they stated yet (docs/design.md AGR-8, MEM-22), by
 * asking for `people.stated_age`, and keeps the answer once it is yes: a migration is never taken back, so
 * the column stays. Until the migration has run, nobody has a stated age, an age is not saved, and who is
 * under 18 is read as it was before, so a server whose code is newer than its database keeps reading and
 * changing people.
 */
final class StatedAgeColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('people', 'stated_age');
        }

        return $this->found;
    }
}
