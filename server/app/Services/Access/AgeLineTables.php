<?php

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the database keeps age lines (AGE-4): asks once whether `area_age_lines` is there and keeps a yes,
 * since one migration makes both tables and a migration is never taken back.
 *
 * Where it is absent every band at every tool and area reads alone and nothing is read from the tables, so
 * a server whose code is newer than its database still reads tools and areas and answers their writes.
 */
final class AgeLineTables
{
    /** Whether the tables were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the tables are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('area_age_lines');
        }

        return $this->found;
    }
}
