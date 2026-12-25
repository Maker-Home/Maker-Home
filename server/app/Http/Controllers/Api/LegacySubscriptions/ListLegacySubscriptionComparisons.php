<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparison;
use App\Services\LegacySubscriptions\LegacySubscriptionComparison as Comparison;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the legacy subscriptions on record set beside the ones the payment companies run themselves
 * (MIG-35, PAY-52): one row for each payment plugin that reads its company's subscription payments, in the
 * order the plugins are installed, with how many subscriptions, of what amounts and what intervals, are
 * live there and active here, and each difference between the two, to be explained before the move. It
 * only reads, and records nobody acting. A difference about a person is given only to a caller who may see
 * that person's name and money, and one about a subscription no record here has only to a caller who may
 * also see the payments that matched no member. Worked out whole at each call and paged by the shared pager.
 */
final readonly class ListLegacySubscriptionComparisons
{
    /**
     * @param  Comparison  $comparison  Works it out.
     * @param  CursorPager  $pager  Pages the rows.
     */
    public function __construct(
        private Comparison $comparison,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the comparisons, worked out now.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<LegacySubscriptionComparison>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        return $this->pager->slice($this->comparison->compare(Caller::of($request)), $request->page(), static fn (LegacySubscriptionComparison $row): string => $row->pluginId->value, boundTo: 'legacySubscriptionComparisons');
    }
}
