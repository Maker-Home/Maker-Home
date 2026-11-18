<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * What the bar over an admin list draws (docs/design.md ADM-1, <x-list-bar>), made by {@see ListBars}
 * from the list's declaration and its address. The first row: Views, the search box, Sort. The second: a
 * pill for each filter shown from the start and for each other one that is set, then Add filter with the
 * rest, and Clear filters while any is set. Each part is left out where the person is not shown its field.
 * Every link is the list's address with one thing changed, at its first page.
 */
final readonly class ListBar
{
    /**
     * @param  string  $action  The list's address with no query, where the forms are sent.
     * @param  ?BarField  $search  The search box; null where the list has none or the person is not shown it.
     * @param  array<string, string>  $searchKept  The rest of the list's query, which the search box sends beside it.
     * @param  string  $viewButton  What Views says: "View: Lapsed" while the address is that view's, else "Views".
     * @param  list<BarLink>  $views  The built-in views the person is shown.
     * @param  string  $sortButton  What Sort says: "Sort", or "Sort: " and the order chosen.
     * @param  list<BarLink>  $orders  The orders the person is shown, Default first; none where there are none.
     * @param  list<BarPill>  $pills  The pills of the second row.
     * @param  list<BarPill>  $more  The filters under Add filter.
     * @param  int  $set  How many filters are set.
     * @param  ?string  $clear  The list's address with no filter, the search and the order kept; null while none is set.
     * @param  array<string, string>  $from  What a row's link to a record adds to its query: the list's address, where it may be carried.
     */
    public function __construct(
        public string $action,
        public ?BarField $search,
        public array $searchKept,
        public string $viewButton,
        public array $views,
        public string $sortButton,
        public array $orders,
        public array $pills,
        public array $more,
        public int $set,
        public ?string $clear,
        public array $from,
    ) {}
}
