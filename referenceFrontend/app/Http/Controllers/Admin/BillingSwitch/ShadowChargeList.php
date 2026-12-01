<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ShadowChargeDifference;
use App\ApiClient\ShadowChargeList as ShadowCharges;
use App\Support\Admin\Lists\DatePreset;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * Shadow billing as it declares itself (docs/design.md ADM-1, MIG-15, listShadowCharges): the days of
 * the terms, the last included ("To"), or a preset, and the difference a row shows, both shown from the start. The
 * difference is Any difference, which asks for every difference with commas between, or one of them in
 * the page's own words. It has no search, no orders, no built-in views and no report of its list, since
 * the report the page links to sums the days and takes no filter, and no stepping. The contract names no
 * permission on any filter. It asks the API for a page of the list with the query as the list's reader
 * kept it, and for this month where the address sets neither a preset nor a day.
 */
final readonly class ShadowChargeList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billingSwitch.shadowBilling';

    /** The operation that answers the list. */
    public const string OPERATION = 'listShadowCharges';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminBillingSwitchServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $differences = [implode(',', array_map(static fn (ShadowChargeDifference $difference): string => $difference->value, ShadowChargeDifference::cases())) => 'Any difference'];
        foreach (ShadowChargeDifference::cases() as $difference) {
            $differences[$difference->value] = ShadowChargeWords::difference($difference);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::days('from', 'until', 'Day')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::choice('differences', 'Difference', $differences)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list: of this month where the address sets neither a preset nor a day.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): ShadowCharges|Refusal
    {
        $unset = $query->get('from') === null && $query->get('until') === null;

        return $this->pool->listShadowCharges(
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: ($query->preset('datePreset') ?? ($unset ? DatePreset::of('thisMonth') : null))?->value,
            differences: $query->get('differences'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
