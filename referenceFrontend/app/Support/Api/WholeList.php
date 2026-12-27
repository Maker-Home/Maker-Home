<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;

/**
 * Every row of a list, read page after page to its last (API-5): for a form whose choices, or a page whose
 * facts, must hold every row of a list no rule keeps short. The first page may be asked in the request's pool
 * beside the page's other reads, or come as a record's include; each later page is asked from the cursor the page
 * before gave.
 */
final class WholeList
{
    /**
     * Every row, the first page's and each later page's, in the list's order.
     *
     * @template TPage of object
     * @template TItem
     *
     * @param  PendingCall<TPage>  $first  The first page, asked.
     * @param  \Closure(string): PendingCall<TPage>  $next  Asks the page after a cursor.
     * @param  \Closure(TPage): array{0: list<TItem>, 1: ?string}  $parts  A page's rows and the cursor of the page after it.
     * @return list<TItem>|Refusal The list's refusal of any page.
     */
    public static function every(PendingCall $first, \Closure $next, \Closure $parts): array|Refusal
    {
        $page = $first->answer();
        $rows = [];
        while (true) {
            if ($page instanceof Refusal) {
                return $page;
            }
            [$items, $cursor] = $parts($page);
            $rows = [...$rows, ...$items];
            if ($cursor === null) {
                return $rows;
            }
            $page = $next($cursor)->answer();
        }
    }

    /**
     * Every row of a list whose first page is in hand, a record's include among them: its rows and each later
     * page's, in the list's order.
     *
     * @template TPage of object
     * @template TItem
     *
     * @param  TPage|Refusal  $first  The first page, or the list's refusal of it.
     * @param  \Closure(string): (TPage|Refusal)  $next  Reads the page after a cursor.
     * @param  \Closure(TPage): array{0: list<TItem>, 1: ?string}  $parts  A page's rows and the cursor of the page after it.
     * @return list<TItem>|Refusal The list's refusal of a page.
     */
    public static function after(object $first, \Closure $next, \Closure $parts): array|Refusal
    {
        $page = $first;
        $rows = [];
        while (true) {
            if ($page instanceof Refusal) {
                return $page;
            }
            [$items, $cursor] = $parts($page);
            $rows = [...$rows, ...$items];
            if ($cursor === null) {
                return $rows;
            }
            $page = $next($cursor);
        }
    }
}
