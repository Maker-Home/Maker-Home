<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiPool;
use App\ApiClient\BillingUpcomingRenewalList;
use App\ApiClient\Refusal;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\Lists\DatePreset;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\PresetDays;

/**
 * Upcoming renewals as the list declares itself (docs/design.md ADM-1, PAY-6, listUpcomingRenewals): the
 * days things fall due, the last included ("To"), or a preset, shown from the start. The operation asks its
 * days or a preset: a list whose address sets neither is asked for this month, and where the address sets
 * one day alone, the other is asked as today, for the first, or {@see DAYS_ON} days on from today, for the
 * last. It has no search, no orders, no built-in views, no report and no stepping, and the
 * operation is not paged. The contract names no permission on its filter.
 */
final readonly class UpcomingRenewalList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billing.renewals';

    /** The operation that answers the list. */
    public const string OPERATION = 'listUpcomingRenewals';

    /** How many days on from today the list runs where its address sets no last day. */
    public const int DAYS_ON = 30;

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
                ListFilter::days('from', 'until', 'Due')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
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

        return [$query->get('from') ?? $this->days->today(), $query->get('until') ?? $this->days->fromToday(self::DAYS_ON)];
    }

    /**
     * The list, over the days {@see days()} gives.
     *
     * @param  ListQuery  $query  The list's query.
     */
    public function read(ListQuery $query): BillingUpcomingRenewalList|Refusal
    {
        $preset = $this->preset($query);
        if ($preset !== null) {
            return $this->pool->listUpcomingRenewals(datePreset: $preset->value)->answer();
        }
        [$from, $until] = $this->days($query);

        return $this->pool->listUpcomingRenewals($from, $until)->answer();
    }
}
