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
 * `GET /admin/billing/renewals`: the Upcoming renewals page (docs/design.md PAY-6, PAY-33, MIG-27,
 * listUpcomingRenewals): for each payer and day, what falls due then at its list price, the soonest
 * first, from today to thirty days on as it opens; the filters choose the first and the last day, as
 * the operation filters. Each payer the caller may be given leads to their billing page, where a
 * membership is set to be billed by invoice, or a renewal on hold is resumed. A refusal of the days is
 * drawn in place of the list. It makes one call.
 */
final readonly class ListUpcomingRenewals
{
    /** How many days on from today the list runs as it opens. */
    public const int DAYS_ON = 30;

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
     * @param  Request  $request  The request, with `from` and `to`.
     */
    public function __invoke(Request $request): Response
    {
        $from = OrganizationDays::day(FormInput::query($request, 'from')) ?? $this->days->today();
        $to = OrganizationDays::day(FormInput::query($request, 'to')) ?? $this->days->fromToday(self::DAYS_ON);
        $renewals = $this->api->listUpcomingRenewals($from, $to);

        return new Response($this->views->make('admin.money.billing.renewals', [
            'renewals' => $renewals instanceof Refusal ? $this->refusals->forPerson($renewals, 'listUpcomingRenewals') : $renewals,
            'from' => $from,
            'to' => $to,
        ])->render());
    }
}
