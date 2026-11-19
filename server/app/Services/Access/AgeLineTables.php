<?php

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether `tool_age_lines` and `area_age_lines` are there yet (docs/design.md AGE-4), and
 * keeps the answer once it is yes: one migration makes both, and a migration is never taken back, so they
 * stay. Until it has run, every band at every tool and area reads alone and nothing is read from them, so a
 * server whose code is newer than its database still reads tools and areas and answers their writes.
 */
final class AgeLineTables
{
    /** Whether the tables were found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the tables are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasTable('area_age_lines');
        }

        return $this->found;
    }
}
