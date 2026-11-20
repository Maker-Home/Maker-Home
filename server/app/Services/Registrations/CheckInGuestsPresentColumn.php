<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `event_check_ins` keeps how many of the registration's guests came yet
 * (docs/design.md EVT-9), and keeps the answer once it is yes: a migration is never taken back, so the
 * column stays. Until the migration that adds it has run, a check-in is written and answered without it,
 * every guest the registration brings counted as present, so a server whose code is newer than its
 * database keeps checking people in.
 */
final class CheckInGuestsPresentColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('event_check_ins', 'guests_present');
        }

        return $this->found;
    }
}
