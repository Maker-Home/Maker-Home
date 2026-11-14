<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The database as a process meets it before a table's migration has run: the real connection, read under
 * a table prefix nothing was made with, so every table it names does not exist.
 */
final readonly class AbsentTableConnections implements ConnectionResolverInterface
{
    /**
     * @param  ConnectionInterface  $real  The real connection.
     */
    public function __construct(private ConnectionInterface $real) {}

    /**
     * The real connection under a table prefix nothing was made with.
     *
     * @param  ?string  $name  The connection's name.
     */
    #[\Override]
    public function connection(mixed $name = null): ConnectionInterface
    {
        $prefixed = clone $this->real;
        if ($prefixed instanceof Connection) {
            $prefixed->setTablePrefix('absent_');
            $prefixed->useDefaultQueryGrammar();
        }

        return $prefixed;
    }

    /**
     * The default connection's name.
     */
    #[\Override]
    public function getDefaultConnection(): string
    {
        return 'pgsql';
    }

    /**
     * Nothing to set: there is one connection.
     *
     * @param  string  $name  The name.
     */
    #[\Override]
    public function setDefaultConnection(mixed $name): void {}
}
