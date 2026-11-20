<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * Whose records at the import source a person a membership billed here covers is judged by, against the
 * source's roll (docs/design.md MIG-42, MIG-26).
 */
enum SourceRollJudgedBy: string
{
    /** Records of their own, or every record of a membership of one person. */
    case Person = 'person';

    /** Having none of their own, the records that write their household's membership: its payer's. */
    case Household = 'household';
}
