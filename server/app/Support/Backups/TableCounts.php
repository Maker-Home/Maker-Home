<?php

declare(strict_types=1);

namespace App\Support\Backups;

use Illuminate\Database\Connection;

/**
 * How many rows each table of a database holds (docs/design.md OPS-35), as the connection sees it now:
 * read in a backup's snapshot when it is made, and again in the scratch database it is restored into,
 * so the two can be compared.
 */
final readonly class TableCounts
{
    /**
     * Each table of the connection's schema and its rows, by name, in name order.
     *
     * @param  Connection  $connection  The database.
     * @return array<string, int>
     *
     * @throws BackupFailure When a table's name is not a plain one, so it cannot be counted safely.
     */
    public static function of(Connection $connection): array
    {
        $counts = [];
        foreach ($connection->select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename') as $table) {
            $name = is_object($table) && is_string($table->tablename ?? null) ? $table->tablename : '';
            if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name) !== 1) {
                throw new BackupFailure('A table of the database has a name that is not a plain one, so its rows cannot be counted.');
            }
            $row = $connection->selectOne('SELECT count(*) AS rows FROM "'.$name.'"');
            $counts[$name] = is_object($row) && is_numeric($row->rows ?? null) ? (int) $row->rows : 0;
        }

        return $counts;
    }
}
