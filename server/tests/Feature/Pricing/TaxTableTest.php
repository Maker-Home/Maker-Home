<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\TaxTable;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ChargedTaxRate;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The tax table as the price quote reads it (docs/design.md PAY-66, PAY-67, PAY-69, PAY-72): a rate
 * entered wrongly is corrected for its own day, today's or a later one, by a newer rate; a type is put in a
 * taxed class only on advice; each priced line names the class it was priced in; and a line that gives back
 * part of a charge gives its tax back at the rates the charge carried. Every tax is worked by hand in whole
 * minor units in a comment beside its assertion.
 */
final class TaxTableTest extends PricingTestCase
{
    public function test_a_rate_mistyped_for_today_is_corrected_for_today_and_the_corrected_rate_is_charged(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 750000]);
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);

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
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);

        // 7.5% of 10.00 is 0.75 today; 8% of it is 0.80 from tomorrow, and 80% of it is never charged.
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$item])[0]));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->assertSame([['Sales tax', 80000, 80]], $this->taxesOf($this->quote([$item], $days->today())[0]));
    }

    public function test_a_correction_of_todays_rate_entered_after_tomorrows_rate_and_corrected_again_is_the_rate_in_force(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 750000]);
        $this->pricing->taxClassRate($class, 'Sales tax', 80000, $this->fixture->day(1));
        $this->pricing->taxClassRate($class, 'Sales tax', 75000, $this->fixture->day(0));
        $this->pricing->taxClassRate($class, 'Sales tax', 70000, $this->fixture->day(0));
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);

        // 7% of 10.00 is 0.70 today; 8% of it is 0.80 from tomorrow.
        $this->assertSame([['Sales tax', 70000, 70]], $this->taxesOf($this->quote([$item])[0]));
        $this->assertSame([['Sales tax', 80000, 80]], $this->taxesOf($this->quote([$item], $this->fixture->day(1))[0]));
        [, $as] = $this->signedIn([Permission::MoneyTaxTableView]);
        $read = collect((array) $this->callOperation('GET', '/api/v1/taxTable', headers: $as)->json('classes'))->firstWhere('key', $class->key);
        $this->assertIsArray($read);
        $this->assertSame([['name' => 'Sales tax', 'rateMillionths' => 70000, 'startsOn' => $this->fixture->day(0)], ['name' => 'Sales tax', 'rateMillionths' => 80000, 'startsOn' => $this->fixture->day(1)]], ApiTestCase::withoutTags($read['taxes']));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->assertSame([['Sales tax', 80000, 80]], $this->taxesOf($this->quote([$item], $days->today())[0]));
    }

    public function test_a_class_whose_rates_are_all_of_nothing_is_not_switched_to_taxed_and_one_with_a_rate_ahead_is(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $table = $this->app->make(TaxTable::class);
        $nothing = $this->pricing->taxClass(['State' => 0], taxed: false);
        $ended = $this->pricing->taxClass(['State' => 75000], taxed: false);
        $ahead = $this->pricing->taxClass(['State' => 0], taxed: false);
        $this->pricing->taxClassRate($ahead, 'State', 50000, $this->fixture->day(5));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->pricing->taxClassRate($ended, 'State', 0, $days->today());

        foreach ([$nothing, $ended] as $class) {
            $refused = $table->setClass($class->key, 'Sample class', true, PricingFixture::ADVICE);
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::TaxRateNeeded, $refused->code);
            $this->assertFalse($this->stored(TaxClass::class)->whereKey($class->id)->sole()->taxed);
        }
        $taxed = $table->setClass($ahead->key, 'Sample class', true, PricingFixture::ADVICE);
        $this->assertInstanceOf(TaxClass::class, $taxed);
        $this->assertTrue($taxed->taxed);
    }

    public function test_a_rate_that_waited_on_its_class_past_midnight_is_refused_for_the_day_that_is_over(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $today = $days->today();
        $midnight = $days->momentOf($this->fixture->day(1))->modify('+1 second');
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited, $midnight): void {
            if (! $waited && str_contains($query->sql, '"tax_classes"') && str_contains($query->sql, 'for update')) {
                $waited = true;
                $this->travelTo($midnight);
            }
        });

        $refused = $this->app->make(TaxTable::class)->addRate($class, 'Sales tax', 70000, $today);

        $this->assertTrue($waited);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['startsOn'], array_keys($refused->fields));
        $this->assertSame([75000], $this->stored(Tax::class)->where('tax_class_id', $class->id)->pluck('rate_millionths')->all());
    }

    public function test_a_type_is_put_in_a_taxed_class_on_advice_and_without_it_is_refused_and_stays_untaxed(): void
    {
        $table = $this->app->make(TaxTable::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $this->inNoClass(InvoiceLineType::MembershipTerm);

        $refused = $table->putTypeInClass(InvoiceLineType::MembershipTerm, $class, null);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['advisedBy'], array_keys($refused->fields));
        $this->assertSame([], $this->quote([$this->item(InvoiceLineType::MembershipTerm, 1000)])[0]->taxes);
        $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass(InvoiceLineType::MembershipTerm, $class, PricingFixture::ADVICE));
        // 7.5% of 10.00 is 0.75.
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$this->item(InvoiceLineType::MembershipTerm, 1000)])[0]));
        $this->inNoClass(InvoiceLineType::MembershipTerm);
    }

    public function test_each_priced_line_names_the_class_it_was_priced_in(): void
    {
        $taxed = $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineType::MaterialsFee]);
        $untaxed = $this->pricing->taxClass([], [InvoiceLineType::ClassSeat], taxed: false);
        $apart = $this->pricing->taxClass(['Use tax' => 50000]);
        $this->inNoClass(InvoiceLineType::Donation);

        $lines = $this->quote([
            $this->item(InvoiceLineType::MaterialsFee, 2000),
            $this->item(InvoiceLineType::ClassSeat, 2000),
            $this->item(InvoiceLineType::MaterialsFee, 2000, $apart->key),
            $this->item(InvoiceLineType::Donation, 2000),
        ]);

        $this->assertSame([$taxed->key, $untaxed->key, $apart->key, null], array_map(static fn (PricedLine $line): ?string => $line->taxClassKey, $lines));
        // 7.5% of 20.00 is 1.50; 5% of 20.00 is 1.00.
        $this->assertSame([150, 0, 100, 0], array_map(static fn (PricedLine $line): int => $line->tax()->amount, $lines));
    }

    public function test_a_credit_after_a_rate_rise_gives_back_the_tax_the_charge_carried(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineType::PlanChangeCredit]);
        $this->pricing->taxClassRate($class, 'Sales tax', 80000, $this->fixture->day(1));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $carried = [new ChargedTaxRate('Sales tax', 75000)];

        $this->pricing->taxClass(['Other tax' => 10000], [InvoiceLineType::PlanChangeCredit]);

        [$givenBack, $fromTable] = $this->quote([
            $this->item(InvoiceLineType::PlanChangeCredit, -6000, givesBackTaxes: $carried, givesBackClassKey: $class->key),
            $this->item(InvoiceLineType::PlanChangeCredit, -6000),
        ], $days->today());

        // 7.5% of 60.00 is 4.50 collected and given back; the type's class of today would give back 1% of
        // it, 0.60.
        $this->assertSame([['Sales tax', 75000, -450]], $this->taxesOf($givenBack));
        $this->assertSame([['Other tax', 10000, -60]], $this->taxesOf($fromTable));
        $this->assertSame(-6450, $givenBack->total()->amount);
        $this->assertSame($class->key, $givenBack->taxClassKey, 'A credit is filed in the class of the charge it gives back part of, not its type\'s of the day.');
        $this->inNoClass(InvoiceLineType::PlanChangeCredit);
    }

    public function test_a_credit_of_a_type_in_no_class_still_gives_back_the_tax_the_charge_carried(): void
    {
        $this->inNoClass(InvoiceLineType::PlanChangeCredit);
        $charged = $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);
        [$givenBack, $nothingCarried] = $this->quote([
            $this->item(InvoiceLineType::PlanChangeCredit, -6000, givesBackTaxes: [new ChargedTaxRate('State', 60000), new ChargedTaxRate('County', 15000)], givesBackClassKey: $charged->key),
            $this->item(InvoiceLineType::PlanChangeCredit, -6000, givesBackTaxes: []),
        ]);

        // 6% of 60.00 is 3.60 and 1.5% is 0.90; a charge that carried no tax gives none back.
        $this->assertSame([['State', 60000, -360], ['County', 15000, -90]], $this->taxesOf($givenBack));
        $this->assertSame([], $nothingCarried->taxes);
        $this->assertSame([$charged->key, null], [$givenBack->taxClassKey, $nothingCarried->taxClassKey]);
    }

    public function test_only_a_line_that_gives_back_carries_the_taxes_of_a_charge(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->item(InvoiceLineType::PlanChangeCharge, 6000, givesBackTaxes: [new ChargedTaxRate('Sales tax', 75000)]);
    }

    /**
     * Put a type in no class, whatever an earlier test put it in.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    private function inNoClass(InvoiceLineType $type): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass($type, null, null));
    }

    /**
     * A thing to bill in dollars. One that carries the taxes of a charge names a sample line it gives back part of.
     *
     * @param  InvoiceLineType  $type  Its type.
     * @param  int  $amount  Its amount, in cents.
     * @param  ?string  $taxClassKey  The class it is set apart in.
     * @param  ?list<ChargedTaxRate>  $givesBackTaxes  The taxes of the charge it gives back part of.
     * @param  ?string  $givesBackClassKey  The class that charge was priced in.
     */
    private function item(InvoiceLineType $type, int $amount, ?string $taxClassKey = null, ?array $givesBackTaxes = null, ?string $givesBackClassKey = null): DueItem
    {
        return new DueItem($type, 'sample'.$this->ids->next()->value, 'A sample line', new Money($amount, 'USD'), taxClassKey: $taxClassKey, givesBackTaxes: $givesBackTaxes, givesBackClassKey: $givesBackClassKey, givesBackLineId: $givesBackTaxes === null ? null : 'sampleLine'.$this->ids->next()->value);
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
