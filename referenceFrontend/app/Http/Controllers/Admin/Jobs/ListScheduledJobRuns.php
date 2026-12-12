<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/jobs/runs`: every run of a scheduled job, with its state, start and end
 * (listScheduledJobRuns, docs/design.md OPS-12, ADM-1), drawn from what the list declares
 * ({@see ScheduledJobRunList}): its address is read by the list's reader, and the API is asked with that,
 * paged by its cursor. Over the runs stands the list's bar ({@see ListBars}): Views, with the built-in
 * views; then the bar's one form, with Status and Job, sent by its one Apply; then Clear all. The
 * scheduled job the schedule's Runs sets has no pill and is said in a line of its own, which clears it.
 * An address the reader had to mend is answered with a redirect to the address as mended before anything
 * is read for the bar. A refusal of the list is shown above the runs in the API's words, on a page answered
 * with the status that refusal has on every screen ({@see AdminResponses::statusOf()}). Runs older than a
 * week are purged by the server.
 */
final readonly class ListScheduledJobRuns
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ScheduledJobRunList  $runs  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ScheduledJobRunList $runs,
        private ListRegistry $lists,
        private ListBars $bars,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(ScheduledJobRunList::ROUTE, ScheduledJobRunList::OPERATION);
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
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $runs = $this->runs->page($query);
        $refused = $runs instanceof Refusal ? $this->refusals->forPerson($runs, ScheduledJobRunList::OPERATION) : null;

        return new Response($this->views->make('admin.jobs.runs', [
            'runs' => $runs instanceof Refusal ? null : $runs,
            'listRefusal' => $refused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
