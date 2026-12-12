<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * Why a charge or a refund failed, in the system's own terms (docs/design.md section 8.2, PAY-21): the
 * reason picks what recovery does, so a plugin maps each of its payment company's codes to exactly one.
 */
enum PaymentFailureReason: string
{
    /** Nothing is wrong with the method; the same charge may work later, such as for funds short today. */
    case TryAgainLater = 'tryAgainLater';

    /** This method will never work: closed, reported lost or stolen, or refused for good. */
    case NeverWorks = 'neverWorks';

    /** The payer must act first: confirm the payment with their bank, or update an expired card. */
    case PayerMustAct = 'payerMustAct';

    /** The payment company failed on its own side; nothing is known of the method. */
    case ProviderFault = 'providerFault';
}
