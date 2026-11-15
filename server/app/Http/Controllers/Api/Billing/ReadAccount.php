<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Resources\Billing\BillingAccountSummary;
use App\Models\People\Person;
use App\Services\Billing\BillingAccounts;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one payer's account (docs/design.md PAY-32): the billing day, the next charge with its lines,
 * taxes and total, what is owed and overdue, the credit, the saved method's hints, and each thing billed
 * with its term and its last day paid for. It is the same page for the member and for an admin. The saved
 * method's hints are given only to a caller who may view the person's saved methods, and are left empty
 * for anyone else.
 */
final readonly class ReadAccount
{
    /**
     * @param  BillingAccounts  $accounts  Reads the account.
     */
    public function __construct(private BillingAccounts $accounts) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Person  $personId  The payer the path named.
     */
    public function __invoke(Request $request, Person $personId): BillingAccountSummary
    {
        return $this->accounts->account($personId, Caller::of($request));
    }
}
