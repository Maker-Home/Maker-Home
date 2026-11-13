<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an audit entry may hold of a field (docs/design.md AUD-9). Every column of an audited model is
 * declared in one of the three, on the model.
 */
enum AuditClass: string
{
    /** A password's hash, a second factor's secret, a payment token, a key's hash: the entry says it changed and never holds its value. */
    case Secret = 'secret';

    /** A date of birth, a card number, a contact detail: the values are kept apart from the entry, encrypted, and can be removed (AUD-8). */
    case Sensitive = 'sensitive';

    /** Every other field: its values before and after are in the entry. */
    case Ordinary = 'ordinary';
}
