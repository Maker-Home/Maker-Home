<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the payments a person made (docs/design.md PAY-5, PAY-13, POR-6), the newest first, each with its
 * receipt. A member reads their own; who else may is the permission function's (PRM-15).
 */
final readonly class ListPersonPayments
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * One page of the person's payments.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerPayment>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->reader->payments($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Payment $payment): LedgerPayment => LedgerPayment::of($this->reader->paymentView($payment), $this->reader->personId($payment->recorded_by_person_id)), $page->items), $page->nextCursor);
    }
}
