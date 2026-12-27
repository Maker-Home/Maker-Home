<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerPaidLine;
use App\Models\Ledger\Payment;
use App\Services\Ledger\PaymentPaidLinesInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the lines a payment paid (PAY-5, PAY-12), in the order it paid them: each line's invoice, type, words, amount
 * and taxes, less what a void of the line gave back of it as credit. The payment's read gives the first page as an
 * include, and the page of the payment, its refund form and the page of an order to refund it go on from its cursor,
 * the refund form to offer every line.
 */
final readonly class ListPaymentPaidLines
{
    /**
     * @param  PaymentPaidLinesInclude  $paidLines  The paid lines, paged as the payment's include pages them.
     */
    public function __construct(private PaymentPaidLinesInclude $paidLines) {}

    /**
     * One page of the paid lines.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Payment  $paymentId  The payment the path named.
     * @return Page<LedgerPaidLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Payment $paymentId): Page|Refusal
    {
        return $this->paidLines->page($paymentId, $request->page());
    }
}
