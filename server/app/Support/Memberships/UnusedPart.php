<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Models\Ledger\InvoiceLine;
use App\Services\Memberships\PresentTerms;

/**
 * What is left of a membership's present term from today (docs/design.md PAY-38, MEM-2), as
 * {@see PresentTerms::unused()} works it out: the amount, tax included, and the line
 * of the ledger it is part of.
 */
final readonly class UnusedPart
{
    /**
     * @param  Money  $amount  What is left, tax included, above nothing.
     * @param  InvoiceLine  $line  The present term's line it is part of.
     */
    public function __construct(
        public Money $amount,
        public InvoiceLine $line,
    ) {}
}
