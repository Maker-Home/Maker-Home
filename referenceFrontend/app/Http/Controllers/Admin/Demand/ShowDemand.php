<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\PermissionKey;
use App\ApiClient\Program;
use App\ApiClient\ProgramDemand;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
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
 * `GET /admin/demand`: the Demand tab of the Demand page (docs/design.md EVT-20, REP-10, ADM-1,
 * listPrograms), each class with its demand in numbers and its status, paged by the API's cursor; it opens
 * on the classes with demand, with Show all for every class, and draws Needs more instructors only while
 * Needs a teacher is set; the
 * expiring holders are drawn as {@see ExpiringDemand} says. A row's number of people interested leads to
 * them, and its number of offers to the offers, each drawn disabled where the person may not make its
 * list's call; its Schedule a class opens the session form with the program chosen, drawn disabled for a
 * person who may not call `createSession`. A person who may not read the demand but may
 * open another tab is led to the first of those; one who may open none is refused as the API refuses a
 * missing permission. Both are settled before the address is read. The tab is drawn from what its list
 * declares ({@see DemandList}): its address is read by the list's reader, and the API is asked with
 * that. Over the programs stands the list's bar ({@see ListBars}): one form with Needs a teacher, Unmet
 * demand and Show, sent by its one Apply, then Clear all. An address the reader had to mend is answered with
 * a redirect to the address as mended before anything is read. A refusal is shown above the rows in the
 * API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminResponses::statusOf()}).
 */
final readonly class ShowDemand
{
    /**
     * @param  DemandList  $programs  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page for a person who may open no tab.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  DemandTabs  $tabs  The tabs the person may not open.
     * @param  DemandLinks  $links  Where a program's or a class's name, and a row's numbers, lead.
     * @param  ExpiringDemand  $expiring  Whether the expiring holders are drawn.
     * @param  UrlGenerator  $urls  The tab the person is led to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DemandList $programs,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private DemandTabs $tabs,
        private DemandLinks $links,
        private ExpiringDemand $expiring,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $first = $this->tabs->firstOpen();
        if ($first !== null && $first !== 'admin.demand.index') {
            return new RedirectResponse($this->urls->route($first));
        }
        $unopened = $this->pages->unlessRoleGrants(PermissionKey::EventsDemandView, DemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(DemandList::ROUTE, DemandList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $programs = $this->programs->page($query);
        $refusal = $programs instanceof Refusal ? $this->refusals->forPerson($programs, 'listPrograms') : null;
        $items = $programs instanceof Refusal ? [] : $programs->items;
        $filters = $query->withoutPage();
        $programIds = array_map(static fn (Program $program): string => $program->id, $items);

        return new Response($this->views->make('admin.demand.demand', [
            'programs' => $programs instanceof Refusal ? null : $programs,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => array_diff_key($filters, [DemandList::SHOW => true]) !== [],
            'showAll' => $query->get(DemandList::SHOW) === null ? $this->urls->route(DemandList::ROUTE, $query->with([DemandList::SHOW => DemandList::ALL])) : null,
            'needsTeacherView' => $query->bool('needsTeacher') === true,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'disabledTabs' => $this->tabs->disabled(),
            'programLinks' => $this->links->programs($programIds),
            'classLinks' => $this->links->classes(array_map(static fn (Program $program): ?string => $program->nextSession?->id, $items)),
            'expiring' => $this->expiring->shown(array_map(static fn (Program $program): ?ProgramDemand => $program->demand, $items)),
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
