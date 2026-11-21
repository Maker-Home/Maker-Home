<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * What the bar over an admin list draws (docs/design.md ADM-1, <x-list-bar>), made by {@see ListBars}
 * from the list's declaration and its address. One row: Views; then the bar's one form, which holds the
 * search field, a pill for each filter shown from the start and for each other one that is set, Sort, Add
 * filter with the rest, and Apply; then Clear all while anything is set. Nothing set in the form is sent
 * until Apply. Views lists the built-in views, then the person's own saved views and those others share
 * in one list by name, then Save view while the open view is the person's own, and Save as new view.
 * Clear all clears every filter and the search, and keeps the order and the filters another page set,
 * which have no pill and which the form carries in hidden fields. Each part whose field the person is not
 * shown is drawn disabled where it would stand, saying that they do not have permission for it, and sends
 * nothing. Every person who may open the list keeps views of it.
 *
 * The bar and the list's results are each a part of the page (public/assets/parts.js): Apply, a view,
 * Clear all and the list's pages redraw both in place, and the address follows.
 */
final readonly class ListBar
{
    /** The id of the bar as a part of its page. */
    public const string PART = 'listBar';

    /** The id of the list's results as a part of its page (<x-list-bar.results>). */
    public const string RESULTS = 'listResults';

    /** The parts a list's pages redraw, and Apply, a view and Clear all with Export where the list has it: the bar and the results. */
    public const string TARGET = self::PART.' '.self::RESULTS;

    /** The id of Export as a part of its page (<x-admin.list-export>), which carries the list's filters. */
    public const string EXPORT = 'listExport';

    /** The parts a link in a list's rows or its empty state redraws, where it sets the list's filters and the list has Export: the bar, the results and Export. */
    public const string FILTERED = self::TARGET.' '.self::EXPORT;

    /** The id of the line over the bar that says a filter was set from another page, with its link that drops it, as a part of its page. */
    public const string ELSEWHERE = 'listElsewhere';

    /**
     * @param  string  $action  The list's address with no query, where the form is sent.
     * @param  ?BarField  $search  The search field, disabled where the person is not shown it; null where the list has none.
     * @param  string  $viewButton  What Views says: "View: Lapsed" while a view is open, else "Views".
     * @param  list<BarLink>  $views  The built-in views, each disabled where the person is not shown a field it sets.
     * @param  list<BarView>  $saved  The person's own saved views of the list's report and those others share, by name.
     * @param  ?string  $openView  The saved view's id or the built-in view's key the address names (`view`), which the form carries on; null for none.
     * @param  ?string  $saveView  Where Save view sends the address's filters and order, while the open view is the person's own; null otherwise.
     * @param  ?string  $saveAsNew  The form that saves the address's filters and order as a new view; null where the list has no report.
     * @param  ?BarExport  $export  Export of the list's report, for the page's header; null where the list has none.
     * @param  ?BarPill  $sort  The Sort pill; null where the list declares no order.
     * @param  list<BarPill>  $pills  The pills of the form: those shown from the start, and the others that are set; disabled where the person is not shown its field.
     * @param  list<BarPill>  $more  The filters under Add filter; disabled where the person is not shown its field.
     * @param  int  $set  How many filters are set.
     * @param  ?string  $clear  The list with no filter, no search and no order; null while none is set.
     * @param  array<string, string>  $from  What a row's link to a record adds to its query: the list's address, where it may be carried.
     * @param  string  $address  The list's address as it stands, its path and query without the page, which the forms of its views carry.
     * @param  list<BarSetElsewhere>  $setElsewhere  The filters another page set, which the form carries in hidden fields and the page says in a line.
     * @param  string  $saveViewEtag  The open view's version tag, which Save view sends back, while it is the person's own; empty otherwise.
     */
    public function __construct(
        public string $action,
        public ?BarField $search,
        public string $viewButton,
        public array $views,
        public array $saved,
        public ?string $openView,
        public ?string $saveView,
        public ?string $saveAsNew,
        public ?BarExport $export,
        public ?BarPill $sort,
        public array $pills,
        public array $more,
        public int $set,
        public ?string $clear,
        public array $from,
        public string $address,
        public array $setElsewhere = [],
        public string $saveViewEtag = '',
    ) {}
}
