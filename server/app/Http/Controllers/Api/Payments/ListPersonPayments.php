<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\People\Person;
use App\Services\Ledger\AccountPaymentsInclude;
use App\Services\Ledger\PayerVisibility;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the payments a person made (docs/design.md PAY-5, PAY-13, POR-6), the newest first, each with its
 * receipt. A member reads their own; who else may is the permission function's (PRM-15). The layer gives it only
 * to a caller who reaches the person; a caller who may not also be given their money is refused here naming the
 * permission that shows it, exactly as for an id that names nobody, so no page counts records it may not see
 * (SEC-10, R129).
 */
final readonly class ListPersonPayments
{
    /**
     * @param  AccountPaymentsInclude  $payments  Builds a page, as the include of the account's read does.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the person's money.
     */
    public function __construct(
        private AccountPaymentsInclude $payments,
        private PayerVisibility $visibility,
    ) {}

    /**
     * One page of the person's payments.
     *
     * @param  PagedListRequest  $request  The page, and the caller.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerPayment>|Refusal A refusal with code `permissionMissing` for a person whose money the
     *                                     caller may not be given, or `invalidArgument` for a cursor this list did
     *                                     not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $shown = $this->visibility->forPayersList($request, $personId);
        if ($shown !== true) {
            return $shown;
        }

        return $this->payments->page($personId, $request->page());
    }
}
