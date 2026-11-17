<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Support\Memberships\Money;

/**
 * A change of plan part way through a term, prorated (docs/design.md PAY-38, PAY-42, PAY-44): a credit
 * for the days of the old plan still to come, a charge for the new plan over the same days, or over a whole
 * new term from the day of the change where the term length changes, and the difference, which is what the
 * member pays, or is owed where it is below nothing. The two lines go on one invoice and add up to the
 * difference exactly.
 */
final readonly class ProratedChange
{
    /**
     * @param  ProratedLine  $credit  What the old plan's days still to come were worth.
     * @param  ProratedLine  $charge  What the new plan costs for those days, or for its whole new term.
     * @param  Money  $difference  The charge less the credit; below nothing where the member is owed.
     */
    public function __construct(
        public ProratedLine $credit,
        public ProratedLine $charge,
        public Money $difference,
    ) {}
}
