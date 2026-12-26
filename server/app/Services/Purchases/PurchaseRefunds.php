<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Purchases\PurchaseRefundState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Purchases\Purchase;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundHolds;
use App\Support\Memberships\Money;
use App\Support\Purchases\PurchaseRefund;

/**
 * Where the money of a purchase that could not be given is (PAY-24, P6): worked out when it
 * is read from every payment its charges took, whoever refunds or releases it, in a fixed number of
 * statements however many purchases, payments, refunds and credits there are, and never stored.
 */
final readonly class PurchaseRefunds
{
    /**
     * @param  LedgerReader  $ledger  What each refund gave back.
     */
    public function __construct(
        private LedgerReader $ledger,
    ) {}

    /**
     * Where a purchase's money is: null unless it is unfulfilled, or where no payment of it is recorded or
     * none of it is anywhere below. Of all its payments, by the first that holds any: what refunds under
     * way give back, `underWay`; what still awaits a decision, `heldAsCredit`; what refunds gave back,
     * `refunded`; what was released as credit the buyer can spend, `releasedAsCredit`.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  PurchaseState  $state  Where it stands, worked out now.
     */
    public function of(Purchase $purchase, PurchaseState $state): ?PurchaseRefund
    {
        return $this->ofEach([$purchase], [$purchase->id => $state])[$purchase->id];
    }

    /**
     * Where the money of each of some purchases is, as {@see of()} says it for one: each fact read once for every
     * unfulfilled purchase of them that still asks it, so a page of purchases costs what a page of one does (API-5).
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @param  array<int, PurchaseState>  $states  Where each stands, worked out now, by its row key.
     * @return array<int, ?PurchaseRefund> By the purchase's row key, for each asked.
     */
    public function ofEach(array $purchases, array $states): array
    {
        $answers = [];
        $unfulfilled = [];
        foreach ($purchases as $purchase) {
            $answers[$purchase->id] = null;
            if ($states[$purchase->id] === PurchaseState::Unfulfilled) {
                $unfulfilled[] = $purchase->id;
            }
        }
        if ($unfulfilled === []) {
            return $answers;
        }
        /** @var array<int, list<int>> $paymentsOf By the purchase's row key. */
        $paymentsOf = [];
        /** @var array<int, string> $currencyOf By the purchase's row key: its first payment's. */
        $currencyOf = [];
        $payments = Payment::query()->join('checkouts', 'checkouts.charge_reference', '=', 'payments.reference')
            ->where('payments.method', LedgerPaymentMethod::Plugin)->whereIn('checkouts.purchase_id', $unfulfilled)
            ->orderBy('payments.id')->get(['payments.id', 'payments.currency', 'checkouts.purchase_id']);
        foreach ($payments as $payment) {
            $purchaseKey = (int) $payment->getAttribute('purchase_id');
            if (! in_array($payment->id, $paymentsOf[$purchaseKey] ?? [], true)) {
                $paymentsOf[$purchaseKey][] = $payment->id;
                $currencyOf[$purchaseKey] ??= $payment->currency;
            }
        }
        if ($paymentsOf === []) {
            return $answers;
        }
        $asking = array_keys($paymentsOf);
        $underWay = self::byPurchase($paymentsOf, array_map(static fn (mixed $amount): int => (int) $amount, RefundOrder::query()->whereIn('payment_id', self::paymentKeys($paymentsOf, $asking))
            ->whereIn('state', RefundHolds::underWay())->selectRaw('payment_id, sum(amount) as amount')->groupBy('payment_id')->pluck('amount', 'payment_id')->all()));
        $left = [];
        foreach ($asking as $key) {
            if ($underWay[$key] > 0) {
                $answers[$key] = new PurchaseRefund(PurchaseRefundState::UnderWay, new Money($underWay[$key], $currencyOf[$key]));
            } else {
                $left[] = $key;
            }
        }
        if ($left === []) {
            return $answers;
        }
        $asking = $left;
        $credits = $this->creditsOf(self::paymentKeys($paymentsOf, $asking));
        $held = self::byPurchase($paymentsOf, array_map(static fn (array $credit): int => $credit[0], $credits));
        $released = self::byPurchase($paymentsOf, array_map(static fn (array $credit): int => $credit[1], $credits));
        $left = [];
        foreach ($asking as $key) {
            if ($held[$key] > 0) {
                $answers[$key] = new PurchaseRefund(PurchaseRefundState::HeldAsCredit, new Money($held[$key], $currencyOf[$key]));
            } else {
                $left[] = $key;
            }
        }
        if ($left === []) {
            return $answers;
        }
        $asking = $left;
        $refundsOf = [];
        foreach (Refund::query()->whereIn('payment_id', self::paymentKeys($paymentsOf, $asking))->get(['id', 'payment_id']) as $refund) {
            $refundsOf[$refund->id] = $refund->payment_id;
        }
        $given = [];
        foreach ($this->ledger->refundTotals(array_keys($refundsOf)) as $refundKey => $total) {
            $given[$refundsOf[$refundKey]] = ($given[$refundsOf[$refundKey]] ?? 0) + $total;
        }
        $refunded = self::byPurchase($paymentsOf, $given);
        foreach ($asking as $key) {
            $answers[$key] = match (true) {
                $refunded[$key] > 0 => new PurchaseRefund(PurchaseRefundState::Refunded, new Money($refunded[$key], $currencyOf[$key])),
                $released[$key] > 0 => new PurchaseRefund(PurchaseRefundState::ReleasedAsCredit, new Money($released[$key], $currencyOf[$key])),
                default => null,
            };
        }

        return $answers;
    }

    /**
     * The row keys of the payments of some purchases.
     *
     * @param  array<int, list<int>>  $paymentsOf  Each purchase's payments, by the purchase's row key.
     * @param  list<int>  $purchaseKeys  The purchases asked.
     * @return list<int>
     */
    private static function paymentKeys(array $paymentsOf, array $purchaseKeys): array
    {
        $keys = [];
        foreach ($purchaseKeys as $purchaseKey) {
            $keys = [...$keys, ...$paymentsOf[$purchaseKey]];
        }

        return $keys;
    }

    /**
     * Amounts by payment added up by the purchase each payment is of, for each purchase that has payments.
     *
     * @param  array<int, list<int>>  $paymentsOf  Each purchase's payments, by the purchase's row key.
     * @param  array<int, int>  $byPayment  The amounts, by the payment's row key; a payment left out has nothing.
     * @return array<int, int> By the purchase's row key, in minor units.
     */
    private static function byPurchase(array $paymentsOf, array $byPayment): array
    {
        return array_map(static fn (array $keys): int => array_sum(array_map(static fn (int $key): int => $byPayment[$key] ?? 0, $keys)), $paymentsOf);
    }

    /**
     * What of the credits each of some payments left awaiting a decision still awaits one, and what of them was
     * released to be spent, each less what refunds took back of it. In three statements.
     *
     * @param  list<int>  $paymentKeys  The payments' row keys.
     * @return array<int, array{0: int, 1: int}> By the payment's row key, in minor units: held, then released; a payment that left none is left out.
     */
    private function creditsOf(array $paymentKeys): array
    {
        $credits = Credit::query()->whereIn('from_payment_id', $paymentKeys)->where('awaiting_decision', true)->get(['id', 'amount', 'from_payment_id']);
        $creditKeys = array_values(array_map(static fn (Credit $credit): int => $credit->id, $credits->all()));
        if ($creditKeys === []) {
            return [];
        }
        $released = array_flip(array_map(static fn (mixed $key): int => (int) $key, CreditRelease::query()->whereIn('credit_id', $creditKeys)->pluck('credit_id')->all()));
        $taken = RefundCredit::query()->whereIn('credit_id', $creditKeys)->selectRaw('credit_id, sum(amount) as amount')->groupBy('credit_id')->pluck('amount', 'credit_id')->all();
        $each = [];
        foreach ($credits as $credit) {
            $left = max(0, $credit->amount - (int) ($taken[$credit->id] ?? 0));
            $payment = (int) $credit->from_payment_id;
            $each[$payment] ??= [0, 0];
            $each[$payment][isset($released[$credit->id]) ? 1 : 0] += $left;
        }

        return $each;
    }
}
