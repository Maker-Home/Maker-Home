<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a personal token's record keeps what its person chose it may do yet
 * (docs/design.md API-18), by asking for `sign_in_sessions.scopes`, and keeps the answer once it is yes: a
 * migration is never taken back, so the column stays. Until the migration has run, every personal token
 * carries everything, as before, a token is made with everything, and a narrower one is refused as not
 * available, so a server whose code is newer than its database keeps making, reading and using tokens.
 */
final class PersonalTokenScopesColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('sign_in_sessions', 'scopes');
        }

        return $this->found;
    }
}
