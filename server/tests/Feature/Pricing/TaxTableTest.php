<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Ledger\InvoiceLineKind;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\TaxTable;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ChargedTaxRate;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;

/**
 * The tax table as the price quote reads it (docs/design.md PAY-66, PAY-67, PAY-69, PAY-72): a rate
 * entered wrongly is corrected for its own day, today's or a later one, by a newer rate; a kind is put in a
 * taxed class only on advice; each priced line names the class it was priced in; and a line that gives back
 * part of a charge gives its tax back at the rates the charge carried. Every tax is worked by hand in whole
 * minor units in a comment beside its assertion.
 */
final class TaxTableTest extends PricingTestCase
{
    public function test_a_rate_mistyped_for_today_is_corrected_for_today_and_the_corrected_rate_is_charged(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 750000]);
        $item = $this->item(InvoiceLineKind::Fee, 1000, $class->key);

        // 75% of 10.00 is 7.50.
        $this->assertSame([['Sales tax', 750000, 750]], $this->taxesOf($this->quote([$item])[0]));

        $this->pricing->taxClassRate($class, 'Sales tax', 75000, $this->fixture->day(0));

        // 7.5% of 10.00 is 0.75.
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$item])[0]));
    }

    public function test_a_rate_mistyped_for_a_later_day_is_corrected_before_that_day_and_never_charged(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $this->pricing->taxClassRate($class, 'Sales tax', 800000, $this->fixture->day(1));
        $this->pricing->taxClassRate($class, 'Sales tax', 80000, $this->fixture->day(1));
        $item = $this->item(InvoiceLineKind::Fee, 1000, $class->key);

        // 7.5% of 10.00 is 0.75 today; 8% of it is 0.80 from tomorrow, and 80% of it is never charged.
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$item])[0]));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->assertSame([['Sales tax', 80000, 80]], $this->taxesOf($this->quote([$item], $days->today())[0]));
    }

    public function test_a_kind_is_put_in_a_taxed_class_on_advice_and_without_it_is_refused_and_stays_untaxed(): void
    {
        $table = $this->app->make(TaxTable::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $this->inNoClass(InvoiceLineKind::MembershipTerm);

        $refused = $table->putKindInClass(InvoiceLineKind::MembershipTerm, $class, null);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['advisedBy'], array_keys($refused->fields));
        $this->assertSame([], $this->quote([$this->item(InvoiceLineKind::MembershipTerm, 1000)])[0]->taxes);
        $this->assertNotInstanceOf(Refusal::class, $table->putKindInClass(InvoiceLineKind::MembershipTerm, $class, PricingFixture::ADVICE));
        // 7.5% of 10.00 is 0.75.
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$this->item(InvoiceLineKind::MembershipTerm, 1000)])[0]));
        $this->inNoClass(InvoiceLineKind::MembershipTerm);
    }

    public function test_each_priced_line_names_the_class_it_was_priced_in(): void
    {
        $taxed = $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineKind::MaterialsFee]);
        $untaxed = $this->pricing->taxClass([], [InvoiceLineKind::NoShowFee], taxed: false);
        $apart = $this->pricing->taxClass(['Use tax' => 50000]);
        $this->inNoClass(InvoiceLineKind::Donation);

        $lines = $this->quote([
            $this->item(InvoiceLineKind::MaterialsFee, 2000),
            $this->item(InvoiceLineKind::NoShowFee, 2000),
            $this->item(InvoiceLineKind::MaterialsFee, 2000, $apart->key),
            $this->item(InvoiceLineKind::Donation, 2000),
        ]);

        $this->assertSame([$taxed->key, $untaxed->key, $apart->key, null], array_map(static fn (PricedLine $line): ?string => $line->taxClassKey, $lines));
        // 7.5% of 20.00 is 1.50; 5% of 20.00 is 1.00.
        $this->assertSame([150, 0, 100, 0], array_map(static fn (PricedLine $line): int => $line->tax()->amount, $lines));
    }

    public function test_a_credit_after_a_rate_rise_gives_back_the_tax_the_charge_carried(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineKind::PlanChangeCredit]);
        $this->pricing->taxClassRate($class, 'Sales tax', 80000, $this->fixture->day(1));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $carried = [new ChargedTaxRate('Sales tax', 75000)];

        [$givenBack, $fromTable] = $this->quote([
            $this->item(InvoiceLineKind::PlanChangeCredit, -6000, givesBackTaxes: $carried),
            $this->item(InvoiceLineKind::PlanChangeCredit, -6000),
        ], $days->today());

        // 7.5% of 60.00 is 4.50 collected and given back; today's 8% would give back 4.80.
        $this->assertSame([['Sales tax', 75000, -450]], $this->taxesOf($givenBack));
        $this->assertSame([['Sales tax', 80000, -480]], $this->taxesOf($fromTable));
        $this->assertSame(-6450, $givenBack->total()->amount);
        $this->inNoClass(InvoiceLineKind::PlanChangeCredit);
    }

    public function test_a_credit_of_a_kind_in_no_class_still_gives_back_the_tax_the_charge_carried(): void
    {
        $this->inNoClass(InvoiceLineKind::PlanChangeCredit);
        [$givenBack, $nothingCarried] = $this->quote([
            $this->item(InvoiceLineKind::PlanChangeCredit, -6000, givesBackTaxes: [new ChargedTaxRate('State', 60000), new ChargedTaxRate('County', 15000)]),
            $this->item(InvoiceLineKind::PlanChangeCredit, -6000, givesBackTaxes: []),
        ]);

        // 6% of 60.00 is 3.60 and 1.5% is 0.90; a charge that carried no tax gives none back.
        $this->assertSame([['State', 60000, -360], ['County', 15000, -90]], $this->taxesOf($givenBack));
        $this->assertSame([], $nothingCarried->taxes);
        $this->assertNull($givenBack->taxClassKey);
    }

    public function test_only_a_line_that_gives_back_carries_the_taxes_of_a_charge(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->item(InvoiceLineKind::PlanChangeCharge, 6000, givesBackTaxes: [new ChargedTaxRate('Sales tax', 75000)]);
    }

    /**
     * Put a kind in no class, whatever an earlier test put it in.
     *
     * @param  InvoiceLineKind  $kind  The kind.
     */
    private function inNoClass(InvoiceLineKind $kind): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putKindInClass($kind, null, null));
    }

    /**
     * A thing to bill in dollars.
     *
     * @param  InvoiceLineKind  $kind  Its kind.
     * @param  int  $amount  Its amount, in cents.
     * @param  ?string  $taxClassKey  The class it is set apart in.
     * @param  ?list<ChargedTaxRate>  $givesBackTaxes  The taxes of the charge it gives back part of.
     */
    private function item(InvoiceLineKind $kind, int $amount, ?string $taxClassKey = null, ?array $givesBackTaxes = null): DueItem
    {
        return new DueItem($kind, 'sample'.$this->ids->next()->value, 'A sample line', new Money($amount, 'USD'), taxClassKey: $taxClassKey, givesBackTaxes: $givesBackTaxes);
    }

    /**
     * The quote of things on a day, which must not be refused.
     *
     * @param  list<DueItem>  $items  The things.
     * @param  ?string  $day  The day; null for today.
     * @return list<PricedLine>
     */
    private function quote(array $items, ?string $day = null): array
    {
        $answer = $this->app->make(PriceQuotes::class)->quote(new PriceRequest($items, $day ?? $this->fixture->day(0), null, null));
        $this->assertIsArray($answer, $answer instanceof Refusal ? $answer->devMessage : '');

        return $answer;
    }

    /**
     * A line's taxes as name, rate and amount, in the order they were worked out.
     *
     * @param  PricedLine  $line  The line.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function taxesOf(PricedLine $line): array
    {
        return array_map(static fn (LineTax $tax): array => [$tax->name, $tax->rateMillionths, $tax->amount->amount], $line->taxes);
    }
}
