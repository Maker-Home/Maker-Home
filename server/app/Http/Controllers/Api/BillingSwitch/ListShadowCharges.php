<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BillingSwitch;

use App\Http\Requests\BillingSwitch\ListShadowChargesRequest;
use App\Http\Resources\ShadowBilling\ShadowCharge;
use App\Services\Lists\DayRanges;
use App\Services\ShadowBilling\ShadowChargeList;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what this system would have charged while the import source bills, beside what the source charged
 * (docs/design.md MIG-15, MIG-40): an admin's page of shadow billing reads it before any membership is
 * switched, to see and explain every difference. Each row is one term of a membership as it fell due here,
 * with what it would have cost before tax, its tax and its total, and the source's renewal invoice of the
 * same payer raised nearest that day, within 15 days, with its own figures and what was paid of it. A row
 * differs by `amount`, `tax` or `day`; by `notCharged` where a whole import run that ended after the day
 * brought no renewal invoice for it; and a renewal invoice the source raised that nothing here expected is
 * a row of its own, `notExpected`. Newest day first. Nothing is charged, invoiced or written by it. A row
 * is given only to a caller who may see its payer's name and money.
 */
final readonly class ListShadowCharges
{
    /**
     * @param  ShadowChargeList  $list  Reads the comparison.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(private ShadowChargeList $list, private DayRanges $ranges) {}

    /**
     * One page of it.
     *
     * @param  ListShadowChargesRequest  $request  The filters and the page.
     * @return Page<ShadowCharge>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListShadowChargesRequest $request): Page|Refusal
    {
        return $this->list->page($request->filter($this->ranges), $request->page(), Caller::of($request));
    }
}
