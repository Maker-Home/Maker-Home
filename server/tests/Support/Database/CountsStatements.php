<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Counts the statements a call sends to the database, for a test that holds a list's cost by comparison: a page
 * of a few rows against a page of more, never a number (API-5). It is for a test that calls operations.
 */
trait CountsStatements
{
    /**
     * How many statements a call sends to the database.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementCount(\Closure $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $call();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * The path of the page of a list, oldest first, that starts at a row of the test's own, so the page holds that
     * row and those made after it alone, whatever rows earlier tests left before it.
     *
     * @param  string  $list  The list's path, with a query ready for more parameters.
     * @param  string  $id  The row's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $field  The field of an item that holds the id, in dots.
     * @return string The page's path, ready for its limit.
     */
    private function pageFrom(string $list, string $id, array $headers, string $field = 'id'): string
    {
        $cursor = '';
        for ($pages = 0; $pages < 100; $pages++) {
            $page = $this->callOperation('GET', $list.'limit=200'.$cursor, headers: $headers)->assertStatus(200);
            $at = array_search($id, array_map(static fn (mixed $item): mixed => data_get($item, $field), (array) $page->json('items')), true);
            if (is_int($at)) {
                $before = $at === 0 ? $cursor : '&cursor='.urlencode((string) $this->callOperation('GET', $list.'limit='.$at.$cursor, headers: $headers)->assertStatus(200)->json('nextCursor'));

                return $list.ltrim($before, '&').($before === '' ? '' : '&');
            }
            $cursor = '&cursor='.urlencode((string) $page->json('nextCursor'));
        }
        $this->fail("The list holds {$id}.");
    }
}
