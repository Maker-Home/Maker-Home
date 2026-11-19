<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/billingSwitch/shadowBilling`: the Shadow billing page (docs/design.md MIG-15, MIG-40,
 * listShadowCharges): each term of a membership the source still bills, what this system would have
 * charged for it beside what the source charged, and how the two differ, the newest first, a page of the
 * API's list at a time. The filters choose the first and the last day and a difference
 * ({@see ShadowChargeFilters}). A refusal is drawn in place of the list, under the filters. The page links
 * to the report `shadowBilling`, drawn disabled for a person who may not run reports, and a row's invoice
 * for one who may view invoices, whose name is plain words for anyone else. It makes one call.
 */
final readonly class ListShadowCharges
{
    /** The page's title, which the menu's entry also says. */
    public const string TITLE = 'Shadow billing';

    /** The report the page links to. */
    public const string REPORT = 'shadowBilling';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is calling, for the links they may follow.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  UrlGenerator  $urls  Each invoice's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `until`, `difference` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $filters = ShadowChargeFilters::fromQuery($request->query());
        $rows = $this->api->listShadowCharges($filters->from, $filters->until, $filters->differences(), null, $filters->cursor);

        $invoiceLinks = [];
        if (! $rows instanceof Refusal && $this->person->holds(PermissionKey::MoneyInvoiceView)) {
            foreach ($rows->items as $row) {
                if ($row->charged !== null) {
                    $invoiceLinks[$row->charged->invoiceId] = $this->urls->route('admin.invoices.show', ['invoiceId' => $row->charged->invoiceId]);
                }
            }
        }

        return new Response($this->views->make('admin.billingSwitch.shadowBilling', [
            'rows' => $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listShadowCharges') : $rows,
            'filters' => $filters,
            'mayRunReports' => $this->person->holds(PermissionKey::ReportsReportRun),
            'invoiceLinks' => $invoiceLinks,
        ])->render());
    }
}
