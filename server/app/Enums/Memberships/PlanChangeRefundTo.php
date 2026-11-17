<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Where the money a move down made at once gives back goes (docs/design.md PAY-41, D306).
 */
enum PlanChangeRefundTo: string
{
    /** Refunded to the payment method that paid the present term. */
    case PaymentMethod = 'paymentMethod';

    /** Left on the account as credit, which pays coming charges, where the payment cannot be refunded to its method. */
    case Credit = 'credit';
}
