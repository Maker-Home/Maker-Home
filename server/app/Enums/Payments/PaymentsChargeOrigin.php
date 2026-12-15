<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * What ordered a charge (docs/design.md PAY-16, PAY-34): the part that asked for the money, which is told
 * how the charge ended in the transaction that records it, through the follow-up it registered for its
 * origin, so it acts on a failure. Each part that orders charges adds its case at the end of this list.
 */
enum PaymentsChargeOrigin: string
{
    /** A payer, or an admin for them, charged an invoice to the payer's saved method (PAY-19). */
    case InvoicePayment = 'invoicePayment';

    /** A renewal the billing schedule ordered for a payer and a day (PAY-6, PAY-33). */
    case Renewal = 'renewal';

    /** A checkout completed with what the payer's entry gave (PAY-2, PAY-24). */
    case Checkout = 'checkout';

    /** A retry of a recovery case's charge (PAY-21, D63). */
    case RecoveryRetry = 'recoveryRetry';

    /** A change of plan, or a resumption, charged at once (PAY-38, PAY-43). */
    case MembershipChange = 'membershipChange';

    /** An extra service taken or assigned for a charge (SVC-2). */
    case ItemTaken = 'itemTaken';

    /** A registration for a session, paid from the saved method of the person who registered (EVT-3). */
    case SessionRegistration = 'registration';

    /** A change of a registration to a dearer pricing level, paid from the payer's saved method (EVT-44). */
    case SessionPricingLevelChange = 'sessionPricingLevelChange';
}
