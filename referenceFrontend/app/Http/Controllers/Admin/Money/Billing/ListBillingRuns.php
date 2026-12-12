<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/billing/runs`: the Billing runs page (docs/design.md PAY-6, PAY-33, MIG-27, R636, ADM-1,
 * listBillingRuns): for each day and payer, what the billing schedule did, charged, invoiced, paid from
 * credit, found no saved method, skipped or failed, with why, the invoice it raised and the charge it
 * ordered with where that charge stands now, a page of the API's list at a time. It is drawn from what
 * the list declares ({@see BillingRunList}): its address is read by the list's reader, and the API is
 * asked with that, a day it does not set asked as today's default range, six days back to today, which a
 * line under the bar then says, paged by its cursor. Over the list stands the list's bar ({@see ListBars}):
 * one form with Ran, sent by its one Apply, then Clear all. An address the reader had to mend is answered
 * with a redirect to the address as mended before anything is read. A refusal is shown above the rows in
 * the API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminResponses::statusOf()}). It makes one call.
 */
final readonly class ListBillingRuns
{
    /**
     * @param  BillingRunList  $runs  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private BillingRunList $runs,
        private ListRegistry $lists,
        private ListBars $bars,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `until` and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(BillingRunList::ROUTE, BillingRunList::OPERATION);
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
        [$from, $until] = $this->runs->days($query);
        $runs = $this->runs->page($query);
        $refusal = $runs instanceof Refusal ? $this->refusals->forPerson($runs, 'listBillingRuns') : null;

        return new Response($this->views->make('admin.money.billing.runs', [
            'runs' => $runs instanceof Refusal ? null : $runs,
            'refusal' => $refusal,
            'bar' => $bar,
            'from' => $from,
            'until' => $until,
            'byDefault' => $query->get('datePreset') === null && ($query->get('from') === null || $query->get('until') === null),
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
