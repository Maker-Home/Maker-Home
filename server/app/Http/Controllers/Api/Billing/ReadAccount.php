<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Requests\Billing\ReadAccountRequest;
use App\Http\Resources\Billing\BillingAccountSummary;
use App\Models\People\Person;
use App\Services\Billing\BillingAccounts;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;

/**
 * Read one payer's account (docs/design.md PAY-32): the billing day, the next charge with its lines,
 * taxes and total, what is owed and overdue, the credit, the saved method's hints, and each thing billed
 * with its term and its last day paid for. It is the same page for the member and for an admin. The saved
 * method's hints are given only to a caller who may view the person's saved methods, and are left empty
 * for anyone else.
 *
 * The account is the one of the payer, read by the payer's path and one segment more. A caller names in
 * `include` what to give beside it (API-25, R577, R579): the payer's saved methods, invoices and payments,
 * each the first page of its own list under the payer, which goes on from the page's `nextCursor`. The answer
 * then carries `included`, `includable` and `includeWaiting`. An include the caller may not be given is left
 * out, and the call is never refused for it. Without `include` the account alone is answered.
 */
final readonly class ReadAccount
{
    /**
     * @param  BillingAccounts  $accounts  Reads the account.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private BillingAccounts $accounts,
        private IncludeReader $includes,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadAccountRequest  $request  The includes named, and the caller.
     * @param  Person  $personId  The payer the path named.
     */
    public function __invoke(ReadAccountRequest $request, Person $personId): BillingAccountSummary
    {
        $caller = Caller::of($request);
        $account = $this->accounts->account($personId, $caller);

        return $request->sentInclude() ? $account->withIncluded($this->includes->read($caller, $personId, $personId->publicId(), $request->includes())) : $account;
    }
}
