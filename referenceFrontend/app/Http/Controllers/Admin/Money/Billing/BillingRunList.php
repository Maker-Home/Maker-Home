<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiPool;
use App\ApiClient\BillingRunEntryList;
use App\ApiClient\Refusal;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\Lists\DatePreset;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\PresetDays;

/**
 * The billing runs as the list declares itself (ADM-1, PAY-6, PAY-7, listBillingRuns): the days the runs
 * were on, the last included ("Until"), or a preset, shown from the start. A list whose address sets
 * neither is asked for this month, and where the address sets one day alone the other is asked as
 * {@see DAYS_BACK} days before today, for the first, or today, for the last. It has no search, no orders,
 * no built-in views, no report and no stepping. The contract names no permission on its filter.
 */
final readonly class BillingRunList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billing.runs';

    /** The operation that answers the list. */
    public const string OPERATION = 'listBillingRuns';

    /** How many days before today the list starts where its address sets no first day. */
    public const int DAYS_BACK = 6;

    /** The most days the operation takes a range to span, both ends included. */
    public const int MOST_DAYS = 92;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationDays  $days  Today.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationDays $days,
    ) {}

    /**
     * The list's declaration, which AdminBillingServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::days('from', 'until', 'Ran')->throughLastDay()->withPreset('datePreset', self::MOST_DAYS)->shownFromStart(),
            ],
        );
    }

    /**
     * The preset the API is asked for: the address's, or This month where the address
     * sets neither a preset nor a day, so the list opens on this month.
     *
     * @param  ListQuery  $query  The list's query.
     * @return ?DatePreset Null where the address sets a day.
     */
    public function preset(ListQuery $query): ?DatePreset
    {
        $preset = $query->preset('datePreset');
        $unset = $query->get('from') === null && $query->get('until') === null;

        return $preset ?? ($unset ? DatePreset::of('thisMonth') : null);
    }

    /**
     * The days the list covers: those of the preset it is asked for, or those the address sets, and
     * today's default range for a day it does not.
     *
     * @param  ListQuery  $query  The list's query.
     * @return array{0: string, 1: string} The first day and the last, `Y-m-d`.
     */
    public function days(ListQuery $query): array
    {
        $preset = $this->preset($query);
        if ($preset !== null) {
            [$from, $until] = PresetDays::days($preset, $this->days->now()->setTime(0, 0));

            return [$from->format('Y-m-d'), $until->format('Y-m-d')];
        }

        return [$query->get('from') ?? $this->days->fromToday(-self::DAYS_BACK), $query->get('until') ?? $this->days->today()];
    }

    /**
     * A page of the list, over the days {@see days()} gives.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): BillingRunEntryList|Refusal
    {
        $preset = $this->preset($query);
        if ($preset !== null) {
            return $this->pool->listBillingRuns(datePreset: $preset->value, cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true)->answer();
        }
        [$from, $until] = $this->days($query);

        return $this->pool->listBillingRuns($from, $until, cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true)->answer();
    }
}
