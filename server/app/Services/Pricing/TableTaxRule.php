<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\TaxRule;
use App\Contracts\Pricing\TaxVerdict;
use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Memberships\Money;
use App\Support\Pricing\ChargedTaxRate;
use App\Support\Pricing\Millionths;

/**
 * The tax rule that reads the treasurer's table (docs/design.md INT-10, PAY-66 to PAY-68, PAY-71): each tax
 * in force on the day of the request, on the line's price after the price rules, rounded on its own to the
 * nearest minor unit, half up. A credit line gives its tax back by the same arithmetic; one that gives back
 * part of a line already charged gives it back at the rates that line carried, which its thing names, and
 * not at the table's of the day, and is filed in the class that line was priced in, which its thing names
 * too (PAY-69). A line whose thing names a class there is none of is denied, so a line set apart is never
 * charged as if it were not. The verdict names the class the line was priced in.
 */
final readonly class TableTaxRule implements TaxRule
{
    /** The rule's name. */
    public const string NAME = 'taxTable';

    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * The rule's name.
     */
    #[\Override]
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * The taxes on one line.
     *
     * @param  DueItem  $item  The line.
     * @param  Money  $beforeTax  Its price after the price rules.
     * @param  PriceRequest  $request  The request, whose day the rates are read for.
     */
    #[\Override]
    public function tax(DueItem $item, Money $beforeTax, PriceRequest $request): TaxVerdict
    {
        if ($item->givesBackTaxes !== null) {
            $classKey = $item->givesBackClassKey;
            $rates = array_map(static fn (ChargedTaxRate $charged): array => ['name' => $charged->name, 'rateMillionths' => $charged->rateMillionths], $item->givesBackTaxes);
        } else {
            $taxes = $this->table->taxesOn($item, $request->onDay);
            if ($taxes === null) {
                return TaxVerdict::denied(PriceDenialReason::NotPriced, "The line names the tax class {$item->taxClassKey}, which the tax table does not hold.");
            }
            ['classKey' => $classKey, 'taxes' => $rates] = $taxes;
        }
        $lineTaxes = [];
        foreach ($rates as $tax) {
            $lineTaxes[] = new LineTax($tax['name'], $tax['rateMillionths'], new Money(Millionths::shareOf($beforeTax->amount, $tax['rateMillionths']), $beforeTax->currency));
        }

        return TaxVerdict::taxed($lineTaxes, $classKey);
    }
}
