<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Capabilities\PaymentChargeMadeElsewhere;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PluginWork;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The payment company's own id for the charge of a payment (docs/design.md PAY-10, PAY-50, D217): the
 * charge's own for a payment taken here, and, for one the import brought, the id an admin gives once,
 * copied from the company's dashboard, so the payment can be given back through the plugin kept for its
 * source. The id is held to the payment before it is kept: the plugin reads that charge from the company,
 * and it must have been taken, not be voided, carry none of the system's ids, take the payment's amount in
 * its currency, be taken within a day of the payment, and, where both give them, on a card of the same
 * last four digits. Nothing the company answered is kept but the id, where the import would have put it;
 * who gave it, and when, is the audit entry.
 */
final readonly class CompanyReferences
{
    /** How long a write waits for the lock of an id, or of the payer's ledger, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The most days a charge's day may be from the payment's. */
    private const int MOST_DAYS_APART = 1;

    /** The seconds in a day. */
    private const int DAY_SECONDS = 86_400;

    /**
     * @param  RefundOrders  $refunds  The charge of a payment taken here, and the plugin named for an import's source.
     * @param  ImportedPaymentDetails  $imported  What the import kept of a payment, and where the id is kept.
     * @param  PluginRegistry  $registry  Hands the plugin out for past work.
     * @param  NamedLock  $locks  The lock of an id, and the payer's ledger lock.
     * @param  MembershipDays  $days  A moment's day in the organization's time zone.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RefundOrders $refunds,
        private ImportedPaymentDetails $imported,
        private PluginRegistry $registry,
        private NamedLock $locks,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * The payment company's own id for a payment's charge: the charge's own for one taken here, the kept
     * one for one the import brought; null where none is known.
     *
     * @param  Payment  $payment  The payment.
     */
    public function of(Payment $payment): ?string
    {
        if ($payment->brought_by_import) {
            return $this->imported->of($payment)?->company_reference;
        }

        return $this->refunds->chargeOf($payment)?->company_reference;
    }

    /**
     * Give the payment company's own id for the charge of a payment the import brought, inside the
     * operation's transaction: the read of the charge before any write, and the id kept only where it
     * matches. The same id again changes nothing; another takes its place by the same steps.
     *
     * @param  Payment  $payment  The payment.
     * @param  string  $companyReference  The company's own id for the charge, as its dashboard shows it.
     * @return true|Refusal A refusal with code `notRefundableHere` for a payment the import did not bring,
     *                      one a charge here took, or one whose source names no plugin that gives back a
     *                      charge made elsewhere; `pluginNotOffered` where that plugin cannot be asked now;
     *                      `chargeNotMatched` naming in `fields.companyReference` what does not match, or
     *                      that another payment carries the id; what the company's read refuses, as
     *                      `unavailable`; `refundUnderWay` once a refund of the payment is confirmed.
     */
    public function set(Payment $payment, string $companyReference): true|Refusal
    {
        if (! $payment->brought_by_import || $this->refunds->chargeOf($payment) !== null || Charge::query()->where('public_id', $payment->reference)->exists()) {
            return RefundOrders::notRefundable();
        }
        $named = $this->refunds->importedPaymentsPlugin($payment);
        if ($named === null || ! $named->can(PaymentAbility::RefundsChargesMadeElsewhere)) {
            return new Refusal(RefusalCode::NotRefundableHere, 'The payment company this payment was taken through is not set up here to give payments back.', 'No plugin is named for the payment\'s import source, or the one named does not refund a charge made elsewhere (PAY-50, D217).');
        }
        $plugin = $this->registry->paymentPlugin($named, PluginWork::Past);
        if (! $plugin instanceof GuardedPaymentPlugin) {
            return new Refusal(RefusalCode::PluginNotOffered, 'The payment company that took this payment cannot be asked about it now.', 'The plugin named for the payment\'s import source is not handed out for past work (PAY-50).');
        }
        if (! $this->locks->takeForTransaction('paymentReports.companyReference.'.hash('sha256', $companyReference), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'Another check of this charge is being made. Try again shortly.', 'Another write of the same id held its lock past the wait.');
        }
        $carried = ImportedPaymentDetail::query()->where('company_reference', $companyReference)->where('payment_id', '!=', $payment->id)->exists()
            || Charge::query()->where('company_reference', $companyReference)->exists();
        if ($carried) {
            return self::notMatched('Another payment carries this charge ID already.', 'The id is kept for another payment the import brought, or a charge here carries it.');
        }
        $read = $plugin->readChargeMadeElsewhere($companyReference);
        if ($read instanceof Refusal) {
            return $read;
        }
        $mismatch = $read === null ? 'The payment company has no charge with that ID.' : $this->mismatchOf($read, $payment);
        if ($mismatch !== null) {
            $this->log->warning('A charge id given for an imported payment did not match it', ['paymentId' => $payment->public_id]);

            return self::notMatched($mismatch, 'The charge the payment company holds under that id is not this payment\'s: read fields.companyReference.');
        }
        if (! $this->locks->takeForTransaction(Ledger::payerLock($payment->payer_person_id), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'Another change of this payer\'s money is being made. Try again shortly.', 'The payer\'s ledger lock was held past the wait.');
        }
        $confirmed = RefundOrder::query()->where('payment_id', $payment->id)->whereNotNull('confirmed_at')
            ->where('state', '!=', PaymentReportsRefundState::Failed->value)->exists();
        if ($confirmed) {
            return new Refusal(RefusalCode::RefundUnderWay, 'A refund of this payment is confirmed already, so its charge ID is not changed now.', 'A refund order of the payment is confirmed and not failed (PAY-10).');
        }
        if ($this->imported->keep($payment, $companyReference, null)) {
            $this->log->info('The payment company\'s id for an imported payment\'s charge was given', ['paymentId' => $payment->public_id]);
        }

        return true;
    }

    /**
     * What of a charge read from the payment company does not match a payment, in an admin's words; null
     * where it matches.
     *
     * @param  PaymentChargeMadeElsewhere  $charge  The charge.
     * @param  Payment  $payment  The payment.
     */
    private function mismatchOf(PaymentChargeMadeElsewhere $charge, Payment $payment): ?string
    {
        $paid = new Money($payment->amount, $payment->currency);
        $kept = $this->imported->of($payment)?->card_last_digits;
        $chargeDay = $this->days->dayOf($charge->at);
        $apart = abs(strtotime($chargeDay.' 00:00:00 UTC') - strtotime($payment->received_on.' 00:00:00 UTC')) / self::DAY_SECONDS;

        return match (true) {
            $charge->voided => 'That charge was voided, so nothing of it was kept.',
            $charge->outcome !== PaymentOutcome::Succeeded => 'That charge was not taken.',
            $charge->madeHere => 'That charge was made by this system, not before it.',
            $charge->amount->amount !== $paid->amount || $charge->amount->currency !== $paid->currency => 'That charge is for '.LedgerAmounts::words($charge->amount).', and this payment is '.LedgerAmounts::words($paid).'.',
            $apart > self::MOST_DAYS_APART => 'That charge was taken on '.$chargeDay.', more than a day from this payment, received on '.$payment->received_on.'.',
            $kept !== null && $charge->cardLastFour !== null && $kept !== $charge->cardLastFour => 'That charge was paid with a card ending '.$charge->cardLastFour.', and this payment with one ending '.$kept.'.',
            default => null,
        };
    }

    /**
     * The refusal of an id that does not match, naming the fact.
     *
     * @param  string  $fact  What does not match, in an admin's words.
     * @param  string  $devMessage  For the developer who called.
     */
    private static function notMatched(string $fact, string $devMessage): Refusal
    {
        return new Refusal(RefusalCode::ChargeNotMatched, $fact, $devMessage, ['companyReference' => $fact]);
    }
}
