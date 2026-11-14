<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * One tax on a line (docs/design.md PAY-66, PAY-68): its name and its rate as the tax table had them on the
 * day it was worked out, and its amount, rounded on its own. A line keeps each of its taxes, so a refund
 * gives back the tax with the amount it belonged to (PAY-69). A tax has the sign of the price it is on: a
 * credit line, such as the unused days of a plan changed, gives its tax back with it, so its tax is
 * below nothing ({@see PricedLine} holds the two to one sign).
 */
final readonly class LineTax
{
    /**
     * @param  string  $name  The tax's name, as the tax table holds it.
     * @param  int  $rateMillionths  Its rate, a whole count of millionths: 7.5% is 75000.
     * @param  Money  $amount  What it adds to the line, rounded to the minor unit: below nothing on a credit
     *                         line.
     *
     * @throws \InvalidArgumentException When the name is empty, or the rate is below nothing.
     */
    public function __construct(
        public string $name,
        public int $rateMillionths,
        public Money $amount,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('A tax has a name.');
        }
        if ($rateMillionths < 0) {
            throw new \InvalidArgumentException('A tax rate is nothing or more.');
        }
    }
}
