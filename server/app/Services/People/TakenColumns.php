<?php

declare(strict_types=1);

namespace App\Services\People;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether an orientation photo keeps who took it and when yet (docs/design.md MEM-13,
 * MEM-22), and keeps the answer once it is yes: a migration is never taken back, so the columns stay. The
 * one migration adds both. Until it has run, a photo is kept as it was before, every photo answers that
 * nobody is recorded as having taken it and that it was taken when its record last changed, and a merge
 * moves the person a photo is of alone.
 */
final class TakenColumns
{
    /** Whether the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether both columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumns('person_orientation_photos', ['taken_by_person_id', 'taken_at']);
        }

        return $this->found;
    }
}
