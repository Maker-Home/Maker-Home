<?php

declare(strict_types=1);

namespace Tests\Support\Database;

/**
 * The rows every test of a run shares and none can make under a name of its own: the settings, and the tax
 * class each type of line is in. A test that changes one changes it for every test after it, so the base
 * test case reads them as a test begins and puts them back as it ends (docs/codingStandards.md, Unit and
 * integration tests).
 *
 * It reads and writes on a connection of its own, after the test's application has closed its own, so it
 * sees only what was committed and waits on no lock the test still holds. Putting the rows back is no
 * change of a record: it goes around the audit path, as a test's own clean-up, and writes nothing to the
 * trail.
 */
final class SharedRows
{
    /** The tables, each with a row key `id`. */
    private const array TABLES = ['settings', 'line_type_tax_classes'];

    /**
     * @param  string  $database  The database they were read from.
     * @param  array<string, array<int, array<string, mixed>>>  $rows  Each table's rows, by row key; a table the database does not have is left out.
     */
    private function __construct(
        private readonly string $database,
        private readonly array $rows,
    ) {}

    /**
     * Read the rows as they stand.
     *
     * @param  string  $database  The database's name.
     */
    public static function read(string $database): self
    {
        $connection = self::connect($database);
        $rows = [];
        foreach (self::TABLES as $table) {
            if (self::exists($connection, $table)) {
                $rows[$table] = self::rowsOf($connection, $table);
            }
        }

        return new self($database, $rows);
    }

    /**
     * Put back each row as it was read: a row added since is deleted, a row changed is written back and a
     * row deleted is added again with its own row key, in one transaction.
     */
    public function putBack(): void
    {
        $connection = self::connect($this->database);
        $connection->beginTransaction();
        try {
            foreach ($this->rows as $table => $before) {
                $now = self::rowsOf($connection, $table);
                if ($now === $before) {
                    continue;
                }
                $added = array_diff_key($now, $before);
                if ($added !== []) {
                    $connection->prepare('DELETE FROM '.$table.' WHERE id IN ('.implode(', ', array_fill(0, count($added), '?')).')')->execute(array_keys($added));
                }
                foreach ($before as $id => $row) {
                    // The driver gives a boolean as one, and takes one back only as text.
                    $row = array_map(static fn (mixed $value): mixed => is_bool($value) ? ($value ? 't' : 'f') : $value, $row);
                    if (! isset($now[$id])) {
                        $columns = array_keys($row);
                        $connection->prepare('INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')')->execute(array_values($row));
                    } elseif ($now[$id] !== $before[$id]) {
                        $columns = array_keys($row);
                        $connection->prepare('UPDATE '.$table.' SET '.implode(', ', array_map(static fn (string $column): string => $column.' = ?', $columns)).' WHERE id = ?')->execute([...array_values($row), $id]);
                    }
                }
            }
            $connection->commit();
        } catch (\Throwable $fault) {
            $connection->rollBack();

            throw $fault;
        }
    }

    /**
     * A connection to a database of the run's server.
     *
     * @param  string  $database  The database's name.
     */
    private static function connect(string $database): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.$database,
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Whether the database has a table.
     *
     * @param  \PDO  $connection  The connection.
     * @param  string  $table  The table's name.
     */
    private static function exists(\PDO $connection, string $table): bool
    {
        $statement = $connection->prepare('SELECT to_regclass(?) IS NOT NULL');
        $statement->execute(['public.'.$table]);

        return (bool) $statement->fetchColumn();
    }

    /**
     * Every row of a table, by row key, each column as the driver gives it.
     *
     * @param  \PDO  $connection  The connection.
     * @param  string  $table  The table's name.
     * @return array<int, array<string, mixed>>
     */
    private static function rowsOf(\PDO $connection, string $table): array
    {
        $statement = $connection->query('SELECT * FROM '.$table.' ORDER BY id');
        $rows = [];
        foreach ($statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            /** @var array<string, mixed> $row */
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }
}
