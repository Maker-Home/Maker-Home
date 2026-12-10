<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\WorkingTable;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * The one way this system's code writes a working table (docs/design.md D154): a table on the list in
 * {@see WorkingTable}, written without audit entries because it holds working state, not records.
 *
 * A write is work given to {@see write()}, which opens that one table on the write guard while the work
 * runs: the work's statements may write it, by the query builder or by a raw statement, and nothing
 * else is opened, so a record table is still refused inside. A working table has no model. Reading
 * needs nothing of the store; {@see table()} gives a builder for it, and a write through that builder
 * outside {@see write()} is refused. Laravel's and Passport's own tables are written by them and pass the
 * guard without this.
 */
final readonly class WorkingStore
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Write one working table.
     *
     * @template TResult
     *
     * @param  WorkingTable  $table  The table.
     * @param  Closure(Builder): TResult  $work  The writing, given a builder for the table.
     * @param  ?string  $connectionName  The database it is written in, by its connection's name, such as
     *                                   one a backup was just restored into; the default when null.
     * @return TResult What it returned.
     *
     * @throws \LogicException When the connection is not a guarded one.
     */
    public function write(WorkingTable $table, Closure $work, ?string $connectionName = null): mixed
    {
        $connection = $this->connection($connectionName);

        return $connection->writeGuard()->forWorkingTable($table, static fn (): mixed => $work($connection->table($table->value)));
    }

    /**
     * Run one raw statement against a working table, with its values bound.
     *
     * @param  WorkingTable  $table  The table it writes.
     * @param  string  $sql  The statement.
     * @param  list<mixed>  $bindings  Its values.
     * @return int The rows it affected.
     *
     * @throws \LogicException When the default connection is not the guarded one.
     */
    public function statement(WorkingTable $table, string $sql, array $bindings = []): int
    {
        $connection = $this->connection();

        return $connection->writeGuard()->forWorkingTable($table, static fn (): int => $connection->affectingStatement($sql, $bindings));
    }

    /**
     * Run one raw statement against a working table that answers the rows it wrote, as a `DELETE … RETURNING`
     * does: one statement, so two callers can never both take the same row.
     *
     * @param  WorkingTable  $table  The table it writes.
     * @param  string  $sql  The statement, ending in `RETURNING`.
     * @param  list<mixed>  $bindings  Its values.
     * @return list<\stdClass> The rows it answered.
     *
     * @throws \LogicException When the default connection is not the guarded one.
     */
    public function returning(WorkingTable $table, string $sql, array $bindings = []): array
    {
        $connection = $this->connection();

        /** @var list<\stdClass> */
        return array_values($connection->writeGuard()->forWorkingTable($table, static fn (): array => $connection->select($sql, $bindings, false)));
    }

    /**
     * A builder over a working table, for reading.
     *
     * @param  WorkingTable  $table  The table.
     */
    public function table(WorkingTable $table): Builder
    {
        return $this->connections->connection()->table($table->value);
    }

    /**
     * The guarded connection.
     *
     * @param  ?string  $connectionName  The connection, by name; the default when null.
     *
     * @throws \LogicException When the connection is not one.
     */
    private function connection(?string $connectionName = null): AuditedConnection
    {
        $connection = $this->connections->connection($connectionName);
        if (! $connection instanceof AuditedConnection) {
            throw new \LogicException('Working tables are written only on the guarded connection.');
        }

        return $connection;
    }
}
