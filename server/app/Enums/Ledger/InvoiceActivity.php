<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * What a line of the type `invoice` in a person's activity says happened (docs/design.md ADM-2, PAY-5).
 */
enum InvoiceActivity: string
{
    /** An invoice was raised that is the person's to pay now, or that money of theirs paid. */
    case Raised = 'raised';
}
