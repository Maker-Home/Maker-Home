<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/billing/runs`: the Billing runs page (docs/design.md PAY-6, PAY-33, MIG-27, R636,
 * listBillingRuns): for each day and payer, what the billing schedule did, charged, invoiced, paid from
 * credit, found no saved method, skipped or failed, with why, the invoice it raised and the charge it
 * ordered with where that charge stands now, a page of the API's list at a time. It opens on the last
 * seven days to today; the filters choose the first and the last day, as the operation filters. A
 * refusal of the days is drawn in place of the list, under the filters. It makes one call.
 */
final readonly class ListBillingRuns
{
    /** How many days before today the list opens on. */
    public const int DAYS_BACK = 6;

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationDays  $days  Today.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationDays $days,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `to` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $from = OrganizationDays::day(FormInput::query($request, 'from')) ?? $this->days->fromToday(-self::DAYS_BACK);
        $to = OrganizationDays::day(FormInput::query($request, 'to')) ?? $this->days->today();
        $cursor = FormInput::query($request, 'cursor');
        $runs = $this->api->listBillingRuns($from, $to, $cursor);

        return new Response($this->views->make('admin.money.billing.runs', [
            'runs' => $runs instanceof Refusal ? $this->refusals->forPerson($runs, 'listBillingRuns') : $runs,
            'from' => $from,
            'to' => $to,
            'cursor' => $cursor,
        ])->render());
    }
}
