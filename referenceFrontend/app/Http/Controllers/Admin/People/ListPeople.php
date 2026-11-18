<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people`: the list of people (docs/design.md ADM-1, listPeople), drawn from what the list
 * declares ({@see PeopleList}): its address is read by the list's reader, which keeps what the operation
 * allows and drops the rest, and the API is asked with that, paged by its cursor. The API filters and sorts
 * only on fields the person may see, and a field the person is not shown is dropped from the address.
 * Over the list stands the list's bar ({@see ListBars}): Views, with the built-in views and the saved
 * views of the report `peopleList` ({@see REPORT}), which takes every filter and order of the list; then
 * the bar's one form, with the search, the filters, Sort, Add filter and Apply; then Clear all. Export of
 * the report stands in the page's header. A view opens by its address, whose `view` names which view is
 * open and filters nothing. An address the reader had to mend, a field dropped or an empty one, is
 * answered with a redirect to the address as mended before anything is read for the bar, so the address
 * shown is what is listed; a saved view's id the person is not listed is dropped once the bar is read. Each row's
 * link carries the list's address, so the person's page steps through it. A refusal, a search too short
 * among them, is shown above the list in the API's words, on a page answered with the status that
 * refusal has on every screen ({@see AdminAnswers::statusOf()}).
 */
final readonly class ListPeople
{
    /** The report of this list, which takes its filters and orders by the same names. */
    public const string REPORT = 'peopleList';

    /**
     * @param  PeopleList  $people  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PeopleList $people,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters, the sort and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(PeopleList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $people = $this->people->page($query);
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.people.index', [
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'mayCreate' => $this->access->holds(PermissionKey::MembersPersonCreate),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
