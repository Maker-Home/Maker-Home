<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Reports\ListSavedViewsRequest;
use App\Http\Resources\Reports\SavedViewList;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\SavedViewAnswers;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the saved views a caller is given (docs/design.md REP-3, ADM-1, SEC-10), of every report or of
 * one, the oldest first: a list's page and a report's page draw the views of their own report by its
 * key. A caller is given their own views, and, unless they ask for their own alone, the views other
 * people share of each report whose list they could open, by every permission that list's operation asks
 * ({@see ReportEngine::mayOpenList()}), each asked of the permission function under that list's
 * permission; a view its maker does not share is given to nobody else, and one that holds a filter or an
 * order the caller may not use is not given to them ({@see SavedViewAnswers::usable()}). Each names its
 * maker whole or not at all, and says whether the caller may change it, as the permission function
 * answers: only its maker may.
 */
final readonly class ListSavedViews
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  PermissionAnswer  $permissions  Asked about each view.
     * @param  ReportDefinitions  $definitions  The reports whose shared views may be given.
     * @param  ReportEngine  $engine  Whether the caller could open a report's list.
     * @param  SavedViewAnswers  $answers  Which views the caller may be given, and each as they are given it.
     */
    public function __construct(
        private SavedViews $views,
        private PermissionAnswer $permissions,
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
        private SavedViewAnswers $answers,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListSavedViewsRequest  $request  The report, whether the caller's own alone, and the page.
     * @return SavedViewList|Refusal `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListSavedViewsRequest $request): SavedViewList|Refusal
    {
        $caller = Caller::of($request);
        $person = $this->views->personOf($caller);
        if ($person === null) {
            return new SavedViewList([], null);
        }
        $sharedOf = [];
        if (! $request->mine()) {
            foreach ($this->definitions->all() as $key => $definition) {
                if ($this->engine->mayOpenList($caller, $definition)) {
                    $sharedOf[] = $key;
                }
            }
        }
        $page = $this->views->page($person, $request->page(), $request->reportKey(), $sharedOf);
        if ($page instanceof Refusal) {
            return $page;
        }
        // A view is the caller's own, or one shared with the holders of a list the caller holds it under.
        $items = array_values(array_filter($page->items, fn (SavedViewRecord $view): bool => $this->permissions->forRecord($caller, Permission::ReportsSavedViewOwn, $view) === true
            || ($view->sharedWith() !== null && $this->permissions->forRecord($caller, $view->sharedWith(), $view) === true)));

        return new SavedViewList($this->answers->of($this->answers->usable($items, $caller), $caller), $page->nextCursor);
    }
}
