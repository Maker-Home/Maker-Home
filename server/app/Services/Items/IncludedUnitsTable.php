<?php

declare(strict_types=1);

namespace App\Services\Items;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether the included units of items are there yet (docs/design.md SVC-11;
 * docs/codingStandards.md, Code survives a pending migration): the table `item_included_units` and the
 * columns of `recurring_item_periods` that name a row and a membership, which one migration adds, the
 * columns last. It keeps the answer once it is yes: a migration is never taken back. Until the migration
 * has run, no item includes a unit, no holding is included, every take is charged and every holding
 * billed as before, and a change of an item's included units is refused as unavailable.
 */
final class IncludedUnitsTable
{
    /** Whether the table and the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether they are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The included units are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasColumn('recurring_item_periods', 'membership_id');
        }

        return $this->found;
    }
}
