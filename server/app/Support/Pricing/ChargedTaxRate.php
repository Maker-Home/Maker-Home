<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Support\Ledger\DueItem;

/**
 * One tax a charged line carried, by its name and rate (docs/design.md PAY-69): what a line that gives back
 * part of that charge carries on its {@see DueItem}, so the tax given back is the tax that was collected and
 * not the table's rate of the day the credit is priced.
 */
final readonly class ChargedTaxRate
{
    /**
     * @param  string  $name  The tax's name, as the charged line carried it.
     * @param  int  $rateMillionths  Its rate on the charged line, a whole count of millionths: 7.5% is 75000.
     *
     * @throws \InvalidArgumentException When the name is empty, or the rate is outside nothing and the whole.
     */
    public function __construct(
        public string $name,
        public int $rateMillionths,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('A tax has a name.');
        }
        if ($rateMillionths < 0 || $rateMillionths > Millionths::WHOLE) {
            throw new \InvalidArgumentException("A tax rate is from nothing to the whole, in millionths: {$rateMillionths} is not.");
        }
    }
}
