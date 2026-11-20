<?php

declare(strict_types=1);

namespace Tests\Support\Database;

/**
 * The number of rows in every table of a database, asked of the database in one statement, and the tables
 * whose count rose between two such readings.
 *
 * It reads on a connection of its own, so it can be used where the application is not booted, as at the
 * end of a test class, and so that it sees only what is committed.
 */
final class TableCounts
{
    /**
     * The rows of every table of the public schema, by table name.
     *
     * @param  string  $database  The database's name.
     * @return array<string, int>
     */
    public static function of(string $database): array
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.$database,
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $statement = $connection->query(<<<'SQL'
            SELECT table_name AS name,
                (xpath('/row/c/text()', query_to_xml(format('SELECT count(*) AS c FROM %I.%I', table_schema, table_name), false, true, '')))[1]::text::bigint AS rows
            FROM information_schema.tables
            WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
            ORDER BY table_name
            SQL);
        $counts = [];
        foreach ($statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            /** @var array{name: string, rows: int|string} $row */
            $counts[$row['name']] = (int) $row['rows'];
        }

        return $counts;
    }

    /**
     * The tables that hold more rows in the second reading than in the first, with both counts.
     *
     * @param  array<string, int>  $before  The first reading.
     * @param  array<string, int>  $after  The second reading.
     * @return array<string, array{0: int, 1: int}> Each risen table's count before and after.
     */
    public static function risen(array $before, array $after): array
    {
        $risen = [];
        foreach ($after as $table => $rows) {
            $was = $before[$table] ?? 0;
            if ($rows > $was) {
                $risen[$table] = [$was, $rows];
            }
        }

        return $risen;
    }
}
