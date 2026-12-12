<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BillingSwitch;

use App\Http\Requests\BillingSwitch\ListBillerSwitchesRequest;
use App\Http\Resources\BillingSwitch\BillerSwitch;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the move off the import source (docs/design.md MIG-16, MIG-17, MIG-14): a row for each membership
 * the import source bills, or once billed, with how the source says it renews, the day it is paid
 * through, whether its payer has a card saved here, whether it can be switched now and every reason it
 * cannot, as the switch would refuse it with no reason given, and, once it is billed here, the day it was
 * switched, why, its first charge here and any payment the source still took. Sorted by the member's name,
 * or by the day it is paid through. Nothing is written. A row is given only to a caller who may see its
 * payer's name and money and its holder's name.
 */
final readonly class ListBillerSwitches
{
    /**
     * @param  BillerSwitchList  $list  Reads the list.
     */
    public function __construct(private BillerSwitchList $list) {}

    /**
     * One page of it.
     *
     * @param  ListBillerSwitchesRequest  $request  The filters, the order and the page.
     * @return Page<BillerSwitch>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListBillerSwitchesRequest $request): Page|Refusal
    {
        return $this->list->page($request->filter(), $request->page(), Caller::of($request));
    }
}
