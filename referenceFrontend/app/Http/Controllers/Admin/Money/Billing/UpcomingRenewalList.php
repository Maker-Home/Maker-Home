<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\BillingUpcomingRenewalList;
use App\ApiClient\Refusal;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * Upcoming renewals as the list declares itself (docs/design.md ADM-1, PAY-6, listUpcomingRenewals): the
 * days things fall due, the last included ("Until"), shown from the start. The operation asks both days,
 * so a day the address does not set is asked as today, for the first, and {@see DAYS_ON} days on from
 * today, for the last. It has no search, no orders, no built-in views, no report and no stepping, and the
 * operation is not paged. The contract names no permission on its filter.
 */
final readonly class UpcomingRenewalList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billing.renewals';

    /** How many days on from today the list runs where its address sets no last day. */
    public const int DAYS_ON = 30;

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationDays  $days  Today.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationDays $days,
    ) {}

    /**
     * The list's declaration, which AdminBillingServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listUpcomingRenewals',
            filters: [
                ListFilter::days('from', 'until', 'Due')->throughLastDay()->shownFromStart(),
            ],
        );
    }

    /**
     * The days the API is asked for: those the address sets, and today's default range for the rest.
     *
     * @param  ListQuery  $query  The list's query.
     * @return array{0: string, 1: string} The first day and the last, `Y-m-d`.
     */
    public function days(ListQuery $query): array
    {
        return [$query->get('from') ?? $this->days->today(), $query->get('until') ?? $this->days->fromToday(self::DAYS_ON)];
    }

    /**
     * The list, over the days {@see days()} gives.
     *
     * @param  ListQuery  $query  The list's query.
     */
    public function read(ListQuery $query): BillingUpcomingRenewalList|Refusal
    {
        [$from, $until] = $this->days($query);

        return $this->api->listUpcomingRenewals($from, $until);
    }
}
