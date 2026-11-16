<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerSight;
use App\Services\Purchases\Purchases;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the payments a person made (docs/design.md PAY-5, PAY-13, POR-6), the newest first, each with its
 * receipt. A member reads their own; who else may is the permission function's (PRM-15). The layer gives
 * it only to a caller who may name the person; a caller who may not also be given their money is answered
 * not found here, exactly as for an id that names nobody, so no page counts records it may not see
 * (SEC-10, R129).
 */
final readonly class ListPersonPayments
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayerSight  $sight  Whether the caller may be given the person's money.
     * @param  Purchases  $purchases  The purchase a payment paid for.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerSight $sight,
        private Purchases $purchases,
    ) {}

    /**
     * One page of the person's payments.
     *
     * @param  PagedListRequest  $request  The page, and the caller.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerPayment>|Refusal A refusal with code `notFound` for a person whose money the
     *                                     caller may not be given, or `malformed` for a cursor this list did
     *                                     not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $shown = $this->sight->forPayersList(Caller::of($request), $personId);
        if ($shown !== true) {
            return $shown;
        }
        $page = $this->reader->payments($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Payment $payment): LedgerPayment => LedgerPayment::of($this->reader->paymentView($payment), $this->reader->personId($payment->recorded_by_person_id), $this->purchases->paidBy($payment)), $page->items), $page->nextCursor);
    }
}
