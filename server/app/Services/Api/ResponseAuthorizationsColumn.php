<?php

declare(strict_types=1);

namespace App\Services\Api;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `idempotency_keys` keeps the people a kept answer named by a rule of their
 * part yet (docs/design.md API-4, SEC-10), and keeps the answer once it is yes: a migration is never
 * taken back, so the column stays. Until the migration that adds it has run, an answer is kept as it was
 * before and a repeat is answered from it as before, so a server whose code is newer than its database
 * keeps answering calls that carry a key.
 */
final class ResponseAuthorizationsColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('idempotency_keys', 'response_authorizations');
        }

        return $this->found;
    }
}
