<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Services\Audit\WorkingStore;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The database as one named connection: handed to a {@see WorkingStore} so that it writes on that
 * connection and never on the default one, and so never inside the default connection's transaction.
 */
final readonly class NamedConnectionResolver implements ConnectionResolverInterface
{
    /**
     * @param  ConnectionResolverInterface  $connections  The application's database.
     * @param  string  $name  The connection every call gets.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private string $name,
    ) {}

    /**
     * The named connection, whatever is asked for.
     *
     * @param  ?string  $name  A connection's name; ignored, since this resolver has one connection.
     */
    #[\Override]
    public function connection(mixed $name = null): ConnectionInterface
    {
        return $this->connections->connection($this->name);
    }

    /**
     * The one connection's name.
     */
    #[\Override]
    public function getDefaultConnection(): string
    {
        return $this->name;
    }

    /**
     * Refused: the connection is fixed when the resolver is made.
     *
     * @param  string  $name  Another connection's name.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function setDefaultConnection(mixed $name): void
    {
        throw new \LogicException('This resolver has one connection, fixed when it was made.');
    }
}
