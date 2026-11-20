<?php

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `tool_sessions` is there yet (docs/design.md ACC-9), and keeps the answer once
 * it is yes: a migration is never taken back, so the table stays. The same migration gives a tool its
 * session mode and time, so the table's being there says both are. Until it has run, a check at a tool is
 * answered as before, opening no session and locking no tool, a tool is free, made and changed without its
 * two fields and read as on and off for four hours, hardware has no session, and a merge moves nothing of
 * sessions, so a server whose code is newer than its database keeps answering checks.
 */
final class ToolSessionsTable
{
    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the table is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('tool_sessions');
        }

        return $this->found;
    }
}
