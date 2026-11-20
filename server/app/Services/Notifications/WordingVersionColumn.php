<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `notification_wordings` keeps its wording by version yet (docs/design.md
 * NTF-1, D201), and keeps the answer once it is yes: a migration is never taken back, so the column
 * stays. Until the migration that adds it has run, code that reads the wording answers the default and
 * code that changes it waits, so a server whose code is newer than its database keeps sending.
 */
final class WordingVersionColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('notification_wordings', 'version');
        }

        return $this->found;
    }
}
