<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\ApiClient\Standing;
use App\Http\Controllers\Admin\Reports\ListViews;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people`: the list of people (docs/design.md ADM-1, listPeople), drawn from what the list
 * declares ({@see PeopleList}): its address is read by the list's reader, which keeps what the operation
 * allows and drops the rest, and the API is asked with that, paged by its cursor. The API filters and sorts
 * only on fields the person may see. Over the list stands the list's bar ({@see ListBars}): Views with the
 * built-in views, the search, Sort, the filters shown from the start, Add filter and Clear filters. Each
 * row's link carries the list's address, so the person's page steps through it. A refusal, a search too
 * short among them, is shown above the list in the API's words, on a page answered with the status that
 * refusal has on every screen ({@see AdminAnswers::statusOf()}). Its header offers Saved views and Export
 * of the report `peopleList` ({@see REPORT}), which takes the standing by the same name and none of the
 * list's other filters, each drawn disabled for a person who may not use it. Opened with one of the
 * caller's views of it ({@see ListViews::VIEW}), it reads the view and goes to the list of the view's
 * standing.
 */
final readonly class ListPeople
{
    /** The report that takes this list's standing. */
    public const string REPORT = 'peopleList';

    /** The list's filters the report takes, by the same names. */
    private const array REPORT_TAKES = ['standing'];

    /**
     * @param  PeopleList  $people  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  ListViews  $listViews  The saved view the list is opened with.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PeopleList $people,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private ListViews $listViews,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters, the sort and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $view = $this->listViews->opened($request, self::REPORT, 'People');
        if ($view instanceof Response) {
            return $view;
        }
        if ($view instanceof SavedView) {
            $standing = Standing::tryFrom($view->parameters['standing'] ?? '');

            return new RedirectResponse($this->urls->route(PeopleList::ROUTE, $standing === null ? [] : ['standing' => $standing->value]), 303);
        }
        $list = $this->lists->named(PeopleList::ROUTE);
        $query = ListReader::read($list, $request->query->all());
        $people = $this->people->page($query);
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.people.index', [
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
            'bar' => $this->bars->bar($list, $query),
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'reportFilters' => array_intersect_key($filters, array_flip(self::REPORT_TAKES)),
            'mayCreate' => $this->access->holds(PermissionKey::MembersPersonCreate),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
