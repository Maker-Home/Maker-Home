<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/demand/requests` and `GET /admin/demand/suggestions` (docs/design.md EVT-17,
 * EVT-20, ADM-1, listSessionRequests): the people interested in one program, and the Suggestions tab of Class
 * demand, each paged by the API's cursor. Each is drawn from what its list declares ({@see RequestsList}):
 * its address is read by the list's reader, and over the rows stands the list's bar ({@see ListBars}):
 * Views, with Open, which the ways in open, then Status, sent by its Apply, then Clear all, which keeps the
 * program. An address the reader had to mend is answered with a redirect to the address as mended. The people interested are no tab: they are opened from a
 * program's row of the Demand tab or from the program's page, with the program in the query (`programId`),
 * and the strip keeps Demand marked; opened with no program, the address leads to the Demand tab. The
 * program is read for its name and its totals of the days and the times; where it cannot be read, the
 * page names no program and draws neither. A person's name leads to their page where the person may open
 * people ({@see DemandLinks}). Schedule a class, over the rows of a program not retired, opens the session
 * form with the program chosen, drawn disabled for a person who may not call `createSession`. Each row has Close,
 * which asks the reason; a suggestion also has Set program. Each is drawn disabled for a person who may
 * not make its call; a request no longer open says its status in their place.
 */
final readonly class ShowSessionRequests
{
    /** The Suggestions tab's route; the other is the people interested in a program. */
    public const string SUGGESTIONS = 'admin.demand.suggestions';

    /** The tab the strip marks over the people interested in a program. */
    public const string DEMAND = 'admin.demand.index';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RequestsList  $requests  The lists' calls to the API.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  DemandTabs  $tabs  The tabs the person may not open.
     * @param  DemandLinks  $links  Where a person's name leads.
     * @param  UrlGenerator  $urls  The Demand tab, for an address that names no program.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private RequestsList $requests,
        private AdminResponses $pages,
        private DemandTabs $tabs,
        private DemandLinks $links,
        private UrlGenerator $urls,
        private ListRegistry $lists,
        private ListBars $bars,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the program, the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $suggestions = $request->routeIs(self::SUGGESTIONS);
        $list = $this->lists->named($suggestions ? RequestsList::SUGGESTIONS : RequestsList::ROUTE, RequestsList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $programId = $suggestions ? null : $query->get(DemandTabs::PROGRAM);
        if (! $suggestions && $programId === null) {
            return new RedirectResponse($this->urls->route(self::DEMAND));
        }
        $unopened = $this->pages->unlessRoleGrants('listSessionRequests', DemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $query = $this->bars->shownOnly($list, $query);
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
        $listed = $this->requests->page($query, $suggestions);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listSessionRequests', DemandTabs::TITLE);
        }
        $shown = [
            'listed' => $listed,
            'bar' => $bar,
            'filtered' => $query->without([DemandTabs::PROGRAM])->withoutPage() !== [],
            'kept' => $query->withoutPage(),
            'disabledTabs' => $this->tabs->disabled(),
        ];
        if ($suggestions) {
            return new Response($this->views->make('admin.demand.suggestions', $shown)->render());
        }
        $program = $this->pool->readProgram($programId)->answer();

        return new Response($this->views->make('admin.demand.requests', [
            ...$shown,
            'currentTab' => self::DEMAND,
            'program' => $program instanceof Program ? $program : null,
            'personLinks' => $this->links->people(array_map(static fn (SessionRequest $asked): ?string => $asked->person?->id, $listed->items)),
        ])->render());
    }
}
