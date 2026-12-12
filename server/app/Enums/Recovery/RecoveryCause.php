<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

use App\Enums\Integrations\PaymentFailureReason;

/**
 * Why a case of a failed payment is opened (docs/design.md PAY-21, PAY-22): the cause picks the response,
 * so a case is opened with one. Four are the reasons a charge fails, as the payment plugin reports
 * them; the fifth is that there was nothing to charge; the sixth, that a subscription its payment company
 * runs itself was not paid, which nothing here can charge or retry (PAY-56, PAY-58); the seventh, that a
 * renewal by invoice was still not paid the day after its due day, where no charge was made (PAY-22).
 */
enum RecoveryCause: string
{
    /** The charge failed, and the same charge may work later, such as for funds short today. */
    case TryAgainLater = 'tryAgainLater';

    /** The charge failed, and the method will never work: closed, reported lost or stolen. */
    case NeverWorks = 'neverWorks';

    /** The charge failed until the payer acts: confirms the payment with their bank, or updates a card. */
    case PayerMustAct = 'payerMustAct';

    /** The charge failed on the payment company's own side, and nothing is known of the method. */
    case ProviderFault = 'providerFault';

    /** Nothing was charged, because the payer has no saved method. */
    case NoSavedMethod = 'noSavedMethod';

    /** A payment of a subscription the payment company runs itself failed, was skipped or did not come. */
    case SubscriptionNotPaid = 'subscriptionNotPaid';

    /** An invoice of a renewal by invoice was not paid by its due day, and nothing was charged. */
    case InvoiceNotPaid = 'invoiceNotPaid';

    /**
     * The cause of a case opened for a charge that failed for a reason.
     *
     * @param  PaymentFailureReason  $reason  Why the charge failed.
     */
    public static function ofFailure(PaymentFailureReason $reason): self
    {
        return match ($reason) {
            PaymentFailureReason::TryAgainLater => self::TryAgainLater,
            PaymentFailureReason::NeverWorks => self::NeverWorks,
            PaymentFailureReason::PayerMustAct => self::PayerMustAct,
            PaymentFailureReason::ProviderFault => self::ProviderFault,
        };
    }

    /**
     * Whether a charge was made here and failed, so that the case names that charge.
     */
    public function hadCharge(): bool
    {
        return $this !== self::NoSavedMethod && $this !== self::SubscriptionNotPaid && $this !== self::InvoiceNotPaid;
    }
}
