<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use Illuminate\Support\Facades\DB;

/**
 * Looks for a text in every row of tables the whole run writes to, such as the audit trail, each row
 * read as JSON. The rows are read a batch at a time: a run keeps every test's rows, which together are
 * more than one process holds at once.
 */
final class TableText
{
    private const int BATCH = 500;

    /**
     * Whether any row of the tables holds the text.
     *
     * @param  list<string>  $tables  The tables, each with an `id` column.
     * @param  string  $text  The text looked for.
     *
     * @throws \JsonException When a row holds what JSON cannot write.
     */
    public static function holds(array $tables, string $text): bool
    {
        foreach ($tables as $table) {
            foreach (DB::table($table)->lazyById(self::BATCH) as $row) {
                if (str_contains(json_encode($row, JSON_THROW_ON_ERROR), $text)) {
                    return true;
                }
            }
        }

        return false;
    }
}
