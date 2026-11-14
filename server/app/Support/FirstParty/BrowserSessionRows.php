<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * Laravel's database store of browsers' sessions, but for the row of a session a first-party call runs
 * on (docs/design.md API-16, SEC-54): it names no person and no address beside the session. Laravel would
 * write the person the default guard names and the request's address and browser, which on that path are
 * the token's person, kept as a public id the column cannot hold, and the frontend's own host. The table,
 * the connection and the lifetime are those of the store it stands in for.
 */
final class BrowserSessionRows extends DatabaseSessionHandler
{
    /**
     * The store for the same table, connection and lifetime as a database store.
     *
     * @param  DatabaseSessionHandler  $store  The default store's handler.
     */
    public static function of(DatabaseSessionHandler $store): self
    {
        return new self($store->connection, $store->table, $store->minutes);
    }

    /**
     * Name no person beside the row.
     *
     * @param  array<string, mixed>  $payload  The row's columns, passed by reference; Laravel declares it with no type.
     */
    #[\Override]
    protected function addUserInformation(mixed &$payload): static
    {
        return $this;
    }

    /**
     * Name no address or browser beside the row.
     *
     * @param  array<string, mixed>  $payload  The row's columns, passed by reference; Laravel declares it with no type.
     */
    #[\Override]
    protected function addRequestInformation(mixed &$payload): static
    {
        return $this;
    }
}
