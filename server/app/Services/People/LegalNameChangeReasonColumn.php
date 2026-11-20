<?php

declare(strict_types=1);

namespace App\Services\People;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a person keeps why their legal name last changed yet (docs/design.md MEM-13),
 * and keeps the answer once it is yes: a migration is never taken back, so the column stays. Until the
 * migration that adds it has run, a change of the legal name writes no reason, and a change of a locked
 * legal name, which must keep its reason, is refused until the update finishes.
 */
final class LegalNameChangeReasonColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('people', 'legal_name_change_reason');
        }

        return $this->found;
    }
}
