<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the database keeps who assigned an access card (ACC-18, MEM-22): asks once whether the column is
 * there and keeps a yes, since a migration is never taken back.
 *
 * Where it is absent, every card answers that nobody is recorded as its assigner, and a merge moves the
 * person a card is assigned to alone.
 */
final class AssignedByColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('access_cards', 'assigned_by_person_id');
        }

        return $this->found;
    }
}
