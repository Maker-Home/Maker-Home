<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\BillingRunEntryList;
use App\ApiClient\Refusal;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The billing runs as the list declares itself (docs/design.md ADM-1, PAY-6, R636, listBillingRuns): the
 * days the runs were on, the last included ("Until"), shown from the start. The operation asks both days,
 * so a day the address does not set is asked as {@see DAYS_BACK} days before today, for the first, and
 * today, for the last. It has no search, no orders, no built-in views, no report and no stepping. The
 * contract names no permission on its filter. It asks the API for a page of the list.
 */
final readonly class BillingRunList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billing.runs';

    /** How many days before today the list starts where its address sets no first day. */
    public const int DAYS_BACK = 6;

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
            operation: 'listBillingRuns',
            filters: [
                ListFilter::days('from', 'until', 'Ran')->throughLastDay()->shownFromStart(),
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
        return [$query->get('from') ?? $this->days->fromToday(-self::DAYS_BACK), $query->get('until') ?? $this->days->today()];
    }

    /**
     * A page of the list, over the days {@see days()} gives.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): BillingRunEntryList|Refusal
    {
        [$from, $until] = $this->days($query);

        return $this->api->listBillingRuns($from, $until, cursor: $query->get(ListDeclaration::CURSOR));
    }
}
