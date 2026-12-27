<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\LedgerPaidLine;
use App\ApiClient\LedgerPaidLineList;
use App\ApiClient\LedgerPayment;
use App\ApiClient\LedgerRefund;
use App\ApiClient\LedgerRefundList;
use App\ApiClient\PaymentReportsRefundLine;
use App\ApiClient\PaymentReportsRefundLineList;
use App\ApiClient\PaymentReportsRefundOrder;
use App\ApiClient\PaymentReportsRefundOrderList;
use App\ApiClient\PaymentsCharge;
use App\ApiClient\PaymentsChargeLine;
use App\ApiClient\PaymentsChargeLineList;
use App\ApiClient\Refusal;
use App\Support\Api\WholeList;

/**
 * Every row of a payment's lists that a money page must hold whole (API-25, PAY-10): each line it paid, which its
 * receipt and its refund forms name, each refund of it, which says what is left to give back and which dispute
 * stops a refund, each order to refund it not settled, what an order gives back of each line, and what a charge pays. Each is the include its read gave, then every later
 * page of its list, read from the cursor the page before gave.
 */
final class PaymentIncludes
{
    /** The states of an order not settled, as the include of a payment's orders keeps to them. */
    private const string OPEN_STATES = 'awaitingConfirmation,ordered,sending,pending';

    /**
     * Each line the payment paid, in the order it paid them; none where its read gave no such include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  LedgerPayment  $payment  The payment, read with `paidLines`.
     * @return list<LedgerPaidLine>|Refusal
     */
    public static function paidLines(ApiPool $pool, LedgerPayment $payment): array|Refusal
    {
        $first = $payment->included?->paidLines;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): LedgerPaidLineList|Refusal => $pool->listPaymentPaidLines($payment->id, $cursor)->answer(), static fn (LedgerPaidLineList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * Each refund of the payment, the oldest first; none where its read gave no such include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  LedgerPayment  $payment  The payment, read with `refunds`.
     * @return list<LedgerRefund>|Refusal
     */
    public static function refunds(ApiPool $pool, LedgerPayment $payment): array|Refusal
    {
        $first = $payment->included?->refunds;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): LedgerRefundList|Refusal => $pool->listPaymentRefunds($payment->id, $cursor)->answer(), static fn (LedgerRefundList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * Each order to refund the payment that is not settled yet, the newest first; none where its read gave no such
     * include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  LedgerPayment  $payment  The payment, read with `openRefundOrders`.
     * @return list<PaymentReportsRefundOrder>|Refusal
     */
    public static function openRefundOrders(ApiPool $pool, LedgerPayment $payment): array|Refusal
    {
        $first = $payment->included?->openRefundOrders;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): PaymentReportsRefundOrderList|Refusal => $pool->listRefundOrders(self::OPEN_STATES, paymentId: $payment->id, cursor: $cursor)->answer(), static fn (PaymentReportsRefundOrderList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * What an order gives back of each line, in the order the lines were named; none where its read gave no such
     * include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  PaymentReportsRefundOrder  $order  The order, read with `lines`.
     * @return list<PaymentReportsRefundLine>|Refusal
     */
    public static function orderLines(ApiPool $pool, PaymentReportsRefundOrder $order): array|Refusal
    {
        $first = $order->included?->lines;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): PaymentReportsRefundLineList|Refusal => $pool->listRefundOrderLines($order->id, $cursor)->answer(), static fn (PaymentReportsRefundLineList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * What a charge pays of each invoice line, in order; none where its read gave no such include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  PaymentsCharge  $charge  The charge, read with `lines`.
     * @return list<PaymentsChargeLine>|Refusal
     */
    public static function chargeLines(ApiPool $pool, PaymentsCharge $charge): array|Refusal
    {
        $first = $charge->included?->lines;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): PaymentsChargeLineList|Refusal => $pool->listChargeLines($charge->id, $cursor)->answer(), static fn (PaymentsChargeLineList $page): array => [$page->items, $page->nextCursor]);
    }
}
