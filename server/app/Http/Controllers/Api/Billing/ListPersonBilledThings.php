<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Billing\BillingThing;
use App\Models\People\Person;
use App\Services\Billing\AccountBilledThingsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the things billed to a payer (PAY-32), by what each is: each membership and recurring item the billing
 * schedule bills them for, with its term, its last day paid for, the next days it falls due and is charged, whether
 * it renews by invoice and why its renewal is held. The account's read gives the first page as an include, and the
 * payer's billing page and the portal's payments page go on from its cursor.
 */
final readonly class ListPersonBilledThings
{
    /**
     * @param  AccountBilledThingsInclude  $things  The billed things, paged as the account's include pages them.
     */
    public function __construct(private AccountBilledThingsInclude $things) {}

    /**
     * One page of the billed things.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The account the path named.
     * @return Page<BillingThing>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->things->page($personId, $request->page());
    }
}
