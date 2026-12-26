<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Contract\StringFormat;
use App\Models\Pricing\Tax;
use App\Support\Contract\Example;
use App\Support\Contract\Format;

/**
 * One rate of one tax of a tax class, as the API gives it (PAY-66): never edited; a later
 * rate of the same name takes over from its own day.
 */
#[Example(['name' => 'Sales tax', 'rateMillionths' => 75000, 'startsOn' => '2030-01-01'])]
final readonly class TaxRate
{
    /**
     * @param  string  $name  The tax's name, as an invoice shows it.
     * @param  int  $rateMillionths  The rate, a whole count of millionths: 7.5% is 75000.
     * @param  string  $startsOn  The first day it is in force, in the organization's time zone.
     */
    public function __construct(
        public string $name,
        public int $rateMillionths,
        #[Format(StringFormat::Date)] public string $startsOn,
    ) {}

    /**
     * The answer for a rate.
     *
     * @param  Tax  $tax  The rate, saved.
     */
    public static function of(Tax $tax): self
    {
        return new self($tax->name, $tax->rate_millionths, $tax->starts_on);
    }
}
