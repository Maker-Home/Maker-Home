<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an audit entry may hold of a field (docs/design.md AUD-9). Every field of an audited record is in
 * one of the four.
 */
enum AuditClass: string
{
    /** A password's hash, a second factor's secret, a payment token, a key's hash: the entry says it changed and never holds its value. */
    case Secret = 'secret';

    /** A date of birth, a card number, a contact detail: the values are kept apart from the entry, encrypted, and can be removed (AUD-8). */
    case Sensitive = 'sensitive';

    /** Every other field: its values before and after are in the entry. */
    case Ordinary = 'ordinary';

    /** Bookkeeping the entry's own time or the record's other fields already say: a row's created-at and updated-at, and a column a model declares. It never enters an entry. */
    case Excluded = 'excluded';
}
