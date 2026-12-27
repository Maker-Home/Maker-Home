<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerRefund;
use App\Models\Ledger\Payment;
use App\Services\Ledger\PaymentRefundsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the refunds of a payment (PAY-10, PAY-11), the oldest first: what each gave back, why, when, the dispute it
 * came of, and what of it was taken of credit. The payment's read gives the first page as an include, and the page of
 * the payment goes on from its cursor.
 */
final readonly class ListPaymentRefunds
{
    /**
     * @param  PaymentRefundsInclude  $refunds  The refunds, paged as the payment's include pages them.
     */
    public function __construct(private PaymentRefundsInclude $refunds) {}

    /**
     * One page of the refunds.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Payment  $paymentId  The payment the path named.
     * @return Page<LedgerRefund>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Payment $paymentId): Page|Refusal
    {
        return $this->refunds->page($paymentId, $request->page());
    }
}
