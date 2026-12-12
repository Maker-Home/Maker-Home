<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Records a refund or a reversal a payment company reports of a payment it took for a subscription it runs
 * itself (docs/design.md PAY-56, PAY-10, PAY-11, D223, INT-16). Nothing here orders a refund: the money has
 * already gone back, so it is recorded.
 *
 * The payment is found by the payment company's own id for it. Where the ledger holds it, the refund is
 * recorded by {@see Ledger::refundAsMade()}, the payment's credit first, once for each refund the company
 * names, and the paid-through day stays where it is. A held payment is marked given back, or, where an
 * admin assigned it, the ledger's payment it became is refunded. While the import source bills the
 * membership, a shadow row says what would have been recorded (MIG-37). A refund that arrives before its
 * payment is kept in the subscription's history, and recorded when the payment is ({@see afterPayment()}).
 */
final readonly class LegacySubscriptionRefunds
{
    /** Why a refund the payment company made is recorded. */
    private const string REASON = 'Refunded or reversed at the payment company.';

    /**
     * @param  LegacySubscriptions  $subscriptions  The subscription a refund is about.
     * @param  Ledger  $ledger  Records the refund.
     * @param  MembershipDays  $days  The payment company's day of a moment.
     * @param  LegacyShadowRows  $shadow  What a refund would have recorded while the import source bills.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LegacySubscriptions $subscriptions,
        private Ledger $ledger,
        private MembershipDays $days,
        private LegacyShadowRows $shadow,
        private LoggerInterface $log,
    ) {}

    /**
     * The ledger's reference for a refund the company reports: one for each refund of one payment, so the
     * same refund recorded again moves no money twice.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  LegacySubscriptionReport  $kept  The report of the refund, as kept.
     */
    public static function reference(InstalledPlugin $plugin, LegacySubscriptionReport $kept): string
    {
        return 'subscriptionRefund:'.$plugin->id->value.':'.$kept->payment_reference.':'.($kept->refund_reference ?? $kept->provider_status ?? '');
    }

    /**
     * Record a refund, once its report is kept. Must be called inside a transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call reported it, with a record.
     * @param  LegacySubscriptionReport  $kept  The report of the refund, as kept.
     * @return true|Refusal A refusal with code `unavailable` where the payer was merged into another person
     *                      while it was recorded: the call is tried again.
     */
    public function refunded(InstalledPlugin $plugin, LegacySubscriptionReport $kept): true|Refusal
    {
        if ($kept->type !== SubscriptionReportType::Refunded || $kept->payment_reference === null || $plugin->recordId === null) {
            throw new \LogicException('A refund is recorded from a report of one, that names its payment, from a plugin on record.');
        }
        $payment = Payment::query()->where('reference', LegacySubscriptionPayments::reference($plugin, $kept->payment_reference))->first();
        if ($payment !== null) {
            return $this->record($plugin, $kept, $payment);
        }
        $held = HeldPayment::query()->where('plugin_id', $plugin->recordId)->where('payment_reference', $kept->payment_reference)->lockForUpdate()->first();
        if ($held !== null) {
            return $this->heldGivenBack($plugin, $kept, $held);
        }
        $subscription = $this->subscriptions->byReference($plugin->recordId, $kept->subscription_reference);
        $membership = $subscription === null ? null : Membership::query()->whereKey($subscription->membership_id)->first();
        if ($subscription !== null && $membership !== null && $membership->billed_by !== MembershipBiller::Here) {
            $this->shadow->write($subscription, LegacyShadowRowType::RefundRecorded, $this->days->dayOf($kept->reported_at), $this->amountOf($kept), $kept->public_id);
            $this->log->info('A legacy subscription\'s refund is kept in its history with a shadow row alone while the import source bills its membership', ['legacySubscriptionId' => $subscription->public_id]);

            return true;
        }
        $this->log->info('A legacy subscription\'s refund names no payment on record yet, and is kept until its payment is', ['reportId' => $kept->public_id]);

        return true;
    }

    /**
     * Record the refunds kept of a payment that has just been recorded or held, which arrived before it
     * (INT-16). Must be called inside a transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin, with a record.
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     * @param  string  $paymentReference  The payment company's own id for the payment.
     * @return true|Refusal A refusal with code `unavailable`, as {@see refunded()} gives one.
     */
    public function afterPayment(InstalledPlugin $plugin, string $subscriptionKey, string $paymentReference): true|Refusal
    {
        $kept = LegacySubscriptionReport::query()->where('plugin_id', $plugin->recordId)->where('subscription_reference', $subscriptionKey)
            ->where('type', SubscriptionReportType::Refunded->value)->where('payment_reference', $paymentReference)->orderBy('reported_at')->orderBy('id')->get();
        foreach ($kept as $refund) {
            $done = $this->refunded($plugin, $refund);
            if ($done instanceof Refusal) {
                return $done;
            }
        }

        return true;
    }

    /**
     * Record the refund of a payment the ledger holds.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  LegacySubscriptionReport  $kept  The report of the refund.
     * @param  Payment  $payment  The payment.
     */
    private function record(InstalledPlugin $plugin, LegacySubscriptionReport $kept, Payment $payment): true|Refusal
    {
        $amount = $kept->amount !== null && $kept->amount > 0 && $kept->currency === $payment->currency ? $kept->amount : $payment->amount;
        $refund = $this->ledger->refundAsMade($payment, self::reference($plugin, $kept), self::REASON, $amount, by: ActedBy::system(), creditFirst: true);
        if ($refund instanceof Refusal) {
            if ($refund->code !== RefusalCode::NotFound) {
                throw new \LogicException("The ledger refused a legacy subscription's refund: {$refund->code->value}.");
            }

            return new Refusal(RefusalCode::Unavailable, 'This refund cannot be recorded now. It is tried again.', 'Its payer was merged into another person while it was recorded.');
        }
        $this->log->info('A legacy subscription\'s refund was recorded', ['paymentId' => $payment->public_id, 'refundId' => $refund->public_id]);

        return true;
    }

    /**
     * A held payment given back: marked so, or, where an admin assigned it, the payment it became refunded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  LegacySubscriptionReport  $kept  The report of the refund.
     * @param  HeldPayment  $held  The held payment.
     */
    private function heldGivenBack(InstalledPlugin $plugin, LegacySubscriptionReport $kept, HeldPayment $held): true|Refusal
    {
        if ($held->assigned_payment_id !== null) {
            $payment = Payment::query()->whereKey($held->assigned_payment_id)->first() ?? throw new \LogicException('An assigned held payment\'s payment is always on file.');

            return $this->record($plugin, $kept, $payment);
        }
        if ($held->given_back_at === null) {
            $held->fill(['given_back_at' => $kept->reported_at]);
            $held->save();
            $this->log->info('A held payment was given back at the payment company', ['heldPaymentId' => $held->public_id]);
        }

        return true;
    }

    /**
     * The amount a kept report names; null for none.
     *
     * @param  LegacySubscriptionReport  $kept  The report.
     */
    private function amountOf(LegacySubscriptionReport $kept): ?Money
    {
        return $kept->amount !== null && $kept->currency !== null ? new Money($kept->amount, $kept->currency) : null;
    }
}
