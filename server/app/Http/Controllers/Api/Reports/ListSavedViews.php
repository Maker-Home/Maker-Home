<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reports\SavedView;
use App\Http\Resources\Reports\SavedViewList;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the caller's own saved views (docs/design.md REP-3), of every report, the oldest first. Each is
 * asked of the permission function, which gives a view to the person whose it is alone.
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
     * @param  PagedListRequest  $request  The page.
     * @return SavedViewList|Refusal `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): SavedViewList|Refusal
    {
        $caller = Caller::of($request);
        $person = $this->views->personOf($caller);
        if ($person === null) {
            return new SavedViewList([], null);
        }
        $page = $this->views->page($person, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = array_values(array_filter($page->items, fn (SavedViewRecord $view): bool => $this->permissions->forRecord($caller, Permission::ReportsSavedViewOwn, $view) === true));

        return new SavedViewList(array_map(SavedView::of(...), $items), $page->nextCursor);
    }
}
