<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
 * `GET /admin/billingSwitch/shadowBilling`: the Shadow billing page (docs/design.md MIG-15, MIG-40, ADM-1,
 * listShadowCharges): each term of a membership the source still bills, what this system would have
 * charged for it beside what the source charged, and how the two differ, the newest first, a page of the
 * API's list at a time. It is drawn from what the list declares ({@see ShadowChargeList}): its address is
 * read by the list's reader, and the API is asked with that, paged by its cursor. Over the rows stands the
 * list's bar ({@see ListBars}): one form with Day and Difference, sent by its one Apply, then Clear all.
 * An address the reader had to mend is answered with a redirect to the address as mended before anything
 * is read. A refusal is shown above the rows in the API's words, on a page answered with the status that
 * refusal has on every screen ({@see AdminResponses::statusOf()}). The page links to the report
 * `shadowBilling`, drawn disabled for a person who may not run reports, and a row's invoice for one who may
 * view invoices, whose name is plain words for anyone else. It makes one call.
 */
final readonly class ListShadowCharges
{
    /** The page's title, which the menu's entry also says. */
    public const string TITLE = 'Shadow billing';

    /** The report the page links to. */
    public const string REPORT = 'shadowBilling';

    /**
     * @param  ShadowChargeList  $charges  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $person  Who is calling, for the links they may follow.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  UrlGenerator  $urls  Each invoice's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ShadowChargeList $charges,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `until`, `differences` and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->person->token();
        $list = $this->lists->named(ShadowChargeList::ROUTE, ShadowChargeList::OPERATION);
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
        $rows = $this->charges->page($query);
        $refusal = $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listShadowCharges') : null;

        $invoiceLinks = [];
        if (! $rows instanceof Refusal && $this->person->mayCall('readInvoice')) {
            foreach ($rows->items as $row) {
                if ($row->charged !== null) {
                    $invoiceLinks[$row->charged->invoiceId] = $this->urls->route('admin.invoices.show', ['invoiceId' => $row->charged->invoiceId]);
                }
            }
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.billingSwitch.shadowBilling', [
            'rows' => $rows instanceof Refusal ? null : $rows,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'invoiceLinks' => $invoiceLinks,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
