<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;

/**
 * Why a charge of a saved method did not go through, in the plain words a notice to the payer says it
 * (docs/design.md MSG-2, PAY-21): by the payment company's reason, or that it could not be sent in time
 * where it was dropped. Every notice of a change paid for by a charge that failed says it so.
 */
final class ChargeFailureWords
{
    /**
     * Why the charge did not go through.
     *
     * @param  ?Charge  $charge  The charge; null where none is on record.
     */
    public static function of(?Charge $charge): string
    {
        if ($charge === null || $charge->state === PaymentsChargeState::Dropped) {
            return 'The payment could not be sent to the card in time.';
        }

        return match ($charge->failure_reason) {
            PaymentFailureReason::TryAgainLater => 'The card was declined this time. You can try again later.',
            PaymentFailureReason::PayerMustAct => 'The card was declined. Check it with your bank, or save another card.',
            PaymentFailureReason::ProviderFault => 'The payment company could not take the payment. You can try again later.',
            PaymentFailureReason::NeverWorks, null => 'The card was declined. Save another card to try again.',
        };
    }
}
