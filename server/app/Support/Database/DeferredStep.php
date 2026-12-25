<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;

/**
 * One deferred step of a database migration (docs/reference/records.md, Database changes): SQL, SQL run
 * again until it changes no row, or a closure for work that needs logic.
 *
 * A step is safe to run again and runs outside any transaction. Work on a large table goes in chunks of
 * a few seconds each, so each chunk's locks are released as it finishes: a chunked statement changes a
 * bounded set of rows that still need it (`... WHERE id IN (SELECT id ... LIMIT 5000)`) and is run until
 * it changes none; a closure does its own chunking. A statement PostgreSQL will not run inside a
 * transaction, such as `CREATE INDEX CONCURRENTLY`, is a step. An SQL step is one statement: it is sent
 * as a prepared statement, which PostgreSQL refuses to hold two of, since several sent at once would run
 * as one transaction and hold every lock to the last. A step that builds an index again checks first
 * that no invalid one of that name was left by an interrupted build, since `IF NOT EXISTS` passes over
 * an invalid index.
 */
final readonly class DeferredStep
{
    /**
     * @param  string  $description  What the step does, as status shows it.
     * @param  ?literal-string  $statement  The SQL of an SQL step, written in the migration.
     * @param  bool  $chunked  Whether the statement runs again until it changes no row.
     * @param  ?\Closure(ConnectionInterface): void  $work  The work of a closure step.
     * @param  string|int|null  $needsFreeBytes  The free disk the step needs beyond the standing margin, as a
     *                                           whole number of bytes or as text such as `3GB` (units `B K KB M
     *                                           MB G GB T TB`, a bare number being bytes). Null means the margin
     *                                           is enough, which is right for a step that only writes rows. It
     *                                           is read when the steps run, and a figure that cannot be read
     *                                           refuses the run ({@see ByteSize}).
     *
     * @throws \InvalidArgumentException When the description is empty.
     */
    private function __construct(
        public string $description,
        public ?string $statement,
        public bool $chunked,
        public ?\Closure $work,
        public string|int|null $needsFreeBytes,
    ) {
        if (trim($description) === '') {
            throw new \InvalidArgumentException('A deferred step says what it does.');
        }
    }

    /**
     * A step that runs one SQL text once.
     *
     * @param  string  $description  What it does.
     * @param  literal-string  $statement  The SQL, one statement.
     * @param  string|int|null  $needsFreeBytes  The free disk it needs beyond the margin.
     */
    public static function sql(string $description, string $statement, string|int|null $needsFreeBytes = null): self
    {
        return new self($description, $statement, false, null, $needsFreeBytes);
    }

    /**
     * A step that runs one statement again and again until it changes no row: one chunk each time.
     *
     * @param  string  $description  What it does.
     * @param  literal-string  $statement  One statement that changes a bounded set of the rows still to change.
     * @param  string|int|null  $needsFreeBytes  The free disk it needs beyond the margin.
     */
    public static function chunkedSql(string $description, string $statement, string|int|null $needsFreeBytes = null): self
    {
        return new self($description, $statement, true, null, $needsFreeBytes);
    }

    /**
     * A step whose work needs logic.
     *
     * @param  string  $description  What it does.
     * @param  \Closure(ConnectionInterface): void  $work  The work, given the connection to use.
     * @param  string|int|null  $needsFreeBytes  The free disk it needs beyond the margin.
     */
    public static function closure(string $description, \Closure $work, string|int|null $needsFreeBytes = null): self
    {
        return new self($description, null, false, $work, $needsFreeBytes);
    }

    /**
     * Do the step's work on a connection that has no transaction open.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @return int The number of chunks a chunked statement ran, counting the last that changed nothing;
     *             1 for any other step.
     */
    public function perform(ConnectionInterface $connection): int
    {
        if ($this->work !== null) {
            ($this->work)($connection);

            return 1;
        }
        $statement = $this->statement ?? '';
        if (! $this->chunked) {
            $connection->statement($statement);

            return 1;
        }
        $chunks = 1;
        while ($connection->affectingStatement($statement) > 0) {
            $chunks++;
        }

        return $chunks;
    }
}
