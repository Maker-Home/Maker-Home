<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Purchases\PurchaseRefundState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Checkouts\Checkout;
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
 * Where the money of a purchase that could not be given is (docs/design.md PAY-24, P6): worked out when it
 * is read from every payment its charges took, whoever refunds or releases it, in a fixed number of
 * statements however many payments, refunds and credits there are, and never stored.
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
        if ($state !== PurchaseState::Unfulfilled) {
            return null;
        }
        $payments = Payment::query()->where('method', LedgerPaymentMethod::Plugin)
            ->whereIn('reference', Checkout::query()->where('purchase_id', $purchase->id)->select('charge_reference'))
            ->get(['id', 'currency']);
        if ($payments->isEmpty()) {
            return null;
        }
        $keys = array_values(array_map(static fn (Payment $payment): int => $payment->id, $payments->all()));
        $currency = $payments->firstOrFail()->currency;
        $underWay = (int) RefundOrder::query()->whereIn('payment_id', $keys)->whereIn('state', RefundHolds::underWay())->sum('amount');
        if ($underWay > 0) {
            return new PurchaseRefund(PurchaseRefundState::UnderWay, new Money($underWay, $currency));
        }
        [$held, $released] = $this->creditsOf($keys);
        if ($held > 0) {
            return new PurchaseRefund(PurchaseRefundState::HeldAsCredit, new Money($held, $currency));
        }
        $refunds = array_values(array_map(static fn (mixed $key): int => (int) $key, Refund::query()->whereIn('payment_id', $keys)->pluck('id')->all()));
        $refunded = array_sum($this->ledger->refundTotals($refunds));
        if ($refunded > 0) {
            return new PurchaseRefund(PurchaseRefundState::Refunded, new Money($refunded, $currency));
        }

        return $released > 0 ? new PurchaseRefund(PurchaseRefundState::ReleasedAsCredit, new Money($released, $currency)) : null;
    }

    /**
     * What of the credits some payments left awaiting a decision still awaits one, and what of them was
     * released to be spent, each less what refunds took back of it. In three statements.
     *
     * @param  list<int>  $paymentKeys  The payments' row keys.
     * @return array{0: int, 1: int} In minor units: held, then released.
     */
    private function creditsOf(array $paymentKeys): array
    {
        $credits = Credit::query()->whereIn('from_payment_id', $paymentKeys)->where('awaiting_decision', true)->get(['id', 'amount']);
        $creditKeys = array_values(array_map(static fn (Credit $credit): int => $credit->id, $credits->all()));
        if ($creditKeys === []) {
            return [0, 0];
        }
        $released = array_flip(array_map(static fn (mixed $key): int => (int) $key, CreditRelease::query()->whereIn('credit_id', $creditKeys)->pluck('credit_id')->all()));
        $taken = RefundCredit::query()->whereIn('credit_id', $creditKeys)->selectRaw('credit_id, sum(amount) as amount')->groupBy('credit_id')->pluck('amount', 'credit_id')->all();
        $held = 0;
        $freed = 0;
        foreach ($credits as $credit) {
            $left = max(0, $credit->amount - (int) ($taken[$credit->id] ?? 0));
            if (isset($released[$credit->id])) {
                $freed += $left;
            } else {
                $held += $left;
            }
        }

        return [$held, $freed];
    }
}
