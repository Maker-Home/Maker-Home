<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * How an admin's adjustment corrects a line (docs/design.md PAY-5, P7): the line is never changed, and
 * the adjustment is a row of its own that names it.
 */
enum LedgerAdjustmentType: string
{
    /** The line, or part of it, should never have been charged. */
    case Void = 'void';

    /** What is owed on the line, or part of it, is forgiven. */
    case Waive = 'waive';
}
