<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a saved method draws on (docs/design.md PAY-3).
 */
enum PaymentMethodKind: string
{
    /** A card. */
    case Card = 'card';

    /** A bank account, by a provider that declares bank debit. */
    case BankAccount = 'bankAccount';
}
