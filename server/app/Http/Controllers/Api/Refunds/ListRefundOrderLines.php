<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\PaymentReports\PaymentReportsRefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Services\PaymentReports\RefundOrderLinesInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what an order to give money back gives back of each line the payment paid (PAY-10), in the order the lines
 * were named: each line and its amount. The order's read gives the first page as an include, and the page of the
 * order goes on from its cursor.
 */
final readonly class ListRefundOrderLines
{
    /**
     * @param  RefundOrderLinesInclude  $lines  The lines, paged as the order's include pages them.
     */
    public function __construct(private RefundOrderLinesInclude $lines) {}

    /**
     * One page of the lines.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RefundOrder  $refundOrderId  The order the path named.
     * @return Page<PaymentReportsRefundLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RefundOrder $refundOrderId): Page|Refusal
    {
        return $this->lines->page($refundOrderId, $request->page());
    }
}
