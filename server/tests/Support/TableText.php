<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Whether a text appears anywhere in a table, asked of the database. The run's database keeps every test's
 * residue, so a table such as the audit trail grows with the run: a test that loads a whole table into
 * memory to search it fails once the run is large enough, where the database searches it in place. Each
 * row is searched in its text form, every column at once, so a value is found as stored, unescaped.
 */
final class TableText
{
    /**
     * Whether any row of any of the tables holds the text.
     *
     * @param  list<string>  $tables  The tables, by name.
     * @param  string  $text  The text looked for, which must not be empty.
     *
     * @throws \InvalidArgumentException When the text is empty, which every row would hold.
     */
    public static function anyHolds(array $tables, string $text): bool
    {
        if ($text === '') {
            throw new \InvalidArgumentException('An empty text is in every row.');
        }
        foreach ($tables as $table) {
            /** @var ?object{holds: bool} $found */
            $found = DB::selectOne('SELECT EXISTS (SELECT 1 FROM "'.str_replace('"', '""', $table).'" AS t WHERE strpos(t::text, ?) > 0) AS holds', [$text]);
            if ($found !== null && $found->holds) {
                return true;
            }
        }

        return false;
    }
}
