<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * One tax on a line (docs/design.md PAY-66, PAY-68): its name and its rate as the tax table had them on the
 * day it was worked out, and its amount, rounded on its own. A line keeps each of its taxes, so a refund
 * gives back the tax with the amount it belonged to (PAY-69).
 */
final readonly class LineTax
{
    /**
     * @param  string  $name  The tax's name, as the tax table holds it.
     * @param  int  $rateMillionths  Its rate, a whole count of millionths: 7.5% is 75000.
     * @param  Money  $amount  What it adds to the line, rounded to the minor unit.
     *
     * @throws \InvalidArgumentException When the name is empty, or the rate or the amount is below nothing.
     */
    public function __construct(
        public string $name,
        public int $rateMillionths,
        public Money $amount,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('A tax has a name.');
        }
        if ($rateMillionths < 0 || $amount->amount < 0) {
            throw new \InvalidArgumentException('A tax adds nothing or more.');
        }
    }
}
