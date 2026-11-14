<?php

declare(strict_types=1);

namespace Tests\Unit\Ledger;

use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * A priced line (docs/design.md INT-10, PAY-68, PAY-70): its price before tax, its tax and its total are
 * worked out from its parts, in its one currency; the values it is built from refuse what cannot be.
 */
final class PricedLineTest extends TestCase
{
    public function test_the_price_before_tax_takes_the_adjustments_and_the_total_adds_each_tax(): void
    {
        $line = new PricedLine(
            self::item(5000),
            [new PriceAdjustment(new Money(-1000, 'USD'), 'A sample code', 'sampleCodes'), new PriceAdjustment(new Money(250, 'USD'), 'A sample surcharge', 'sampleSurcharges')],
            [new LineTax('First sample tax', 60000, new Money(255, 'USD')), new LineTax('Second sample tax', 15000, new Money(64, 'USD'))],
        );

        $this->assertSame(4250, $line->beforeTax()->amount);
        $this->assertSame(319, $line->tax()->amount);
        $this->assertSame(4569, $line->total()->amount);
        $this->assertSame('USD', $line->total()->currency);
    }

    public function test_a_line_at_list_price_costs_its_list_price_and_a_credit_line_is_below_nothing(): void
    {
        $this->assertSame(5000, (new PricedLine(self::item(5000)))->total()->amount);
        $this->assertSame(-1200, (new PricedLine(new DueItem(InvoiceLineKind::PlanChangeCredit, 'sampleMembership', 'The unused days of the old plan', new Money(-1200, 'USD'))))->total()->amount);
    }

    public function test_a_taxed_credit_line_gives_its_tax_back_with_it(): void
    {
        $credit = new DueItem(InvoiceLineKind::PlanChangeCredit, 'sampleMembership', 'The unused days of the old plan', new Money(-1200, 'USD'));
        $line = new PricedLine($credit, [], [new LineTax('Sample tax', 60000, new Money(-72, 'USD'))]);

        $this->assertSame(-1200, $line->beforeTax()->amount);
        $this->assertSame(-72, $line->tax()->amount);
        $this->assertSame(-1272, $line->total()->amount);
    }

    public function test_a_tax_of_the_other_sign_from_its_price_is_refused(): void
    {
        $credit = new DueItem(InvoiceLineKind::PlanChangeCredit, 'sampleMembership', 'The unused days of the old plan', new Money(-1200, 'USD'));

        $this->expectException(\InvalidArgumentException::class);
        new PricedLine($credit, [], [new LineTax('Sample tax', 60000, new Money(72, 'USD'))]);
    }

    public function test_a_tax_on_a_line_priced_at_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PricedLine(self::item(500), [new PriceAdjustment(new Money(-500, 'USD'), 'A sample code', 'sampleCodes')], [new LineTax('Sample tax', 60000, new Money(1, 'USD'))]);
    }

    public function test_a_discount_capped_at_the_price_stands_and_one_past_it_is_refused(): void
    {
        $this->assertSame(0, (new PricedLine(self::item(500), [new PriceAdjustment(new Money(-500, 'USD'), 'A sample code', 'sampleCodes')]))->total()->amount);

        $this->expectException(\InvalidArgumentException::class);
        new PricedLine(self::item(500), [new PriceAdjustment(new Money(-600, 'USD'), 'A sample code', 'sampleCodes')]);
    }

    public function test_a_discount_on_a_free_item_is_refused_and_a_surcharge_on_it_stands(): void
    {
        $this->assertSame(200, (new PricedLine(self::item(0), [new PriceAdjustment(new Money(200, 'USD'), 'A sample surcharge', 'sampleSurcharges')]))->total()->amount);
        $this->assertSame(0, (new PricedLine(self::item(0), [new PriceAdjustment(new Money(0, 'USD'), 'A sample code', 'sampleCodes')]))->total()->amount);

        $this->expectException(\InvalidArgumentException::class);
        new PricedLine(self::item(0), [new PriceAdjustment(new Money(-500, 'USD'), 'A sample code', 'sampleCodes')]);
    }

    public function test_a_credit_line_is_adjusted_only_between_its_amount_and_nothing(): void
    {
        $credit = new DueItem(InvoiceLineKind::PlanChangeCredit, 'sampleMembership', 'The unused days of the old plan', new Money(-1000, 'USD'));
        $this->assertSame(-800, (new PricedLine($credit, [new PriceAdjustment(new Money(200, 'USD'), 'A sample rule', 'sampleRules')]))->total()->amount);
        $this->assertSame(0, (new PricedLine($credit, [new PriceAdjustment(new Money(1000, 'USD'), 'A sample rule', 'sampleRules')]))->total()->amount);

        $this->expectException(\InvalidArgumentException::class);
        new PricedLine($credit, [new PriceAdjustment(new Money(-200, 'USD'), 'A sample code', 'sampleCodes')]);
    }

    public function test_a_credit_line_is_never_taken_past_nothing(): void
    {
        $credit = new DueItem(InvoiceLineKind::PlanChangeCredit, 'sampleMembership', 'The unused days of the old plan', new Money(-1000, 'USD'));

        $this->expectException(\InvalidArgumentException::class);
        new PricedLine($credit, [new PriceAdjustment(new Money(1500, 'USD'), 'A sample rule', 'sampleRules')]);
    }

    public function test_a_tax_rate_below_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LineTax('Sample tax', -1, new Money(0, 'USD'));
    }

    public function test_an_amount_in_another_currency_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PricedLine(self::item(5000), [], [new LineTax('Sample tax', 60000, new Money(300, 'EUR'))]);
    }

    public function test_a_term_of_one_day_stands_and_one_that_ends_before_it_starts_is_refused(): void
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $this->assertSame($today, (new LineTerm($today, $today))->endsOn);

        $this->expectException(\InvalidArgumentException::class);
        new LineTerm($today, (new \DateTimeImmutable('yesterday'))->format('Y-m-d'));
    }

    public function test_a_term_whose_day_is_not_a_day_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LineTerm((new \DateTimeImmutable('today'))->format('Y-02-30'), (new \DateTimeImmutable('today'))->format('Y-12-31'));
    }

    public function test_a_thing_to_bill_says_what_it_is(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DueItem(InvoiceLineKind::Fee, 'sampleFee', '  ', new Money(500, 'USD'));
    }

    /**
     * A thing to bill at an amount.
     *
     * @param  int  $amount  Its list price, in minor units.
     */
    private static function item(int $amount): DueItem
    {
        return new DueItem(InvoiceLineKind::Fee, 'sampleFee', 'A sample fee', new Money($amount, 'USD'));
    }
}
