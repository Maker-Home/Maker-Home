<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Reports\ListSavedViewsRequest;
use App\Http\Resources\Reports\SavedView;
use App\Http\Resources\Reports\SavedViewList;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the caller's own saved views (docs/design.md REP-3, ADM-1), of every report or of one, the oldest
 * first: a list's page and a report's page draw the views of their own report by its key. Each is asked
 * of the permission function, which gives a view to the person whose it is alone.
 */
final readonly class ListSavedViews
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  PermissionAnswer  $permissions  Asked about each view.
     */
    public function __construct(
        private SavedViews $views,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListSavedViewsRequest  $request  The report, and the page.
     * @return SavedViewList|Refusal `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListSavedViewsRequest $request): SavedViewList|Refusal
    {
        $caller = Caller::of($request);
        $person = $this->views->personOf($caller);
        if ($person === null) {
            return new SavedViewList([], null);
        }
        $page = $this->views->page($person, $request->page(), $request->reportKey());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = array_values(array_filter($page->items, fn (SavedViewRecord $view): bool => $this->permissions->forRecord($caller, Permission::ReportsSavedViewOwn, $view) === true));

        return new SavedViewList(array_map(SavedView::of(...), $items), $page->nextCursor);
    }
}
