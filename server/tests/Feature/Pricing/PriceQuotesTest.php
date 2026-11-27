<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TableTaxRule;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\PricingRules;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\MemoryLogger;

/**
 * The price quote (docs/design.md INT-10, PAY-65 to PAY-70, D95, D103): the pricing part's fulfilment of
 * the seam, with the tax table and the discount code rule. Nothing is taxed until told, each tax on a line
 * is rounded and named, a rate is in force from its day and not before, a discount comes off before tax, a
 * rule that throws or answers an amount in another currency stops the quote, and a code that cannot be
 * used is one answer whatever the reason.
 */
final class PriceQuotesTest extends PricingTestCase
{
    public function test_the_pricing_part_fulfils_the_seam(): void
    {
        $this->assertInstanceOf(PricingQuotes::class, $this->app->make(PriceQuotes::class));
    }

    public function test_nothing_is_taxed_until_the_treasurer_says_so(): void
    {
        $untaxed = $this->pricing->taxClass(['Sales tax' => 75000], taxed: false);
        $item = $this->item(InvoiceLineType::Fee, 1000, $untaxed->key);

        $lines = $this->quote([$item, $this->item(InvoiceLineType::MaterialsFee, 2000)]);

        foreach ($lines as $line) {
            $this->assertSame([], $line->taxes);
            $this->assertSame($line->item->amount->amount, $line->total()->amount);
        }
    }

    public function test_two_taxes_on_a_line_are_each_rounded_half_up_and_named(): void
    {
        $class = $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);

        $lines = $this->quote([$this->item(InvoiceLineType::Fee, 1010, $class->key), $this->item(InvoiceLineType::Fee, 1030, $class->key)]);

        // 6% of 10.10 is 0.606 and 1.5% is 0.1515; of 10.30, 0.618 and 0.1545.
        $this->assertSame([['County', 15000, 15], ['State', 60000, 61]], $this->taxesOf($lines[0]));
        $this->assertSame([['County', 15000, 15], ['State', 60000, 62]], $this->taxesOf($lines[1]));
        $this->assertSame(1010 + 76, $lines[0]->total()->amount);
    }

    public function test_a_type_put_in_a_taxed_class_is_taxed_and_a_line_set_apart_keeps_its_own_class(): void
    {
        $taxed = $this->pricing->taxClass(['Sales tax' => 75000], [InvoiceLineType::MaterialsFee]);
        $untaxed = $this->pricing->taxClass(taxed: false);

        [$usual, $apart] = $this->quote([$this->item(InvoiceLineType::MaterialsFee, 2000), $this->item(InvoiceLineType::MaterialsFee, 2000, $untaxed->key)]);

        $this->assertSame([['Sales tax', 75000, 150]], $this->taxesOf($usual));
        $this->assertSame([], $apart->taxes);
        $this->assertNotSame($taxed->key, $untaxed->key);
    }

    public function test_a_rate_that_starts_tomorrow_leaves_todays_quote_alone_and_applies_from_its_day(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['Sales tax' => 60000]);
        $this->pricing->taxClassRate($class, 'Sales tax', 75000, $this->fixture->day(1));
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);

        $this->assertSame([['Sales tax', 60000, 60]], $this->taxesOf($this->quote([$item])[0]));

        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->assertSame([['Sales tax', 75000, 75]], $this->taxesOf($this->quote([$item], $days->today())[0]));
    }

    public function test_a_rate_of_nothing_ends_a_tax_from_its_day(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $class = $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);
        $this->pricing->taxClassRate($class, 'County', 0, $this->fixture->day(1));
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);

        $this->assertSame([['County', 15000, 15], ['State', 60000, 60]], $this->taxesOf($this->quote([$item])[0]));
        $this->travelTo($days->momentOf($this->fixture->day(1))->modify('+1 hour'));
        $this->assertSame([['State', 60000, 60]], $this->taxesOf($this->quote([$item], $days->today())[0]));
    }

    public function test_a_credit_line_gives_its_tax_back_to_the_minor_unit(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);

        [$charge, $credit] = $this->quote([$this->item(InvoiceLineType::PlanChangeCharge, 1010, $class->key), $this->item(InvoiceLineType::PlanChangeCredit, -1010, $class->key)]);

        $this->assertSame(76, $charge->tax()->amount);
        $this->assertSame(-76, $credit->tax()->amount);
    }

    public function test_a_line_set_apart_in_a_class_there_is_none_of_is_refused_as_unpriced_and_logged_at_error(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PriceQuotes::class);
        $item = $this->item(InvoiceLineType::Fee, 1000, 'noSuchClass');

        $this->assertRefusal(RefusalCode::PriceUnavailable, $this->quoteOrRefusal([$item]));

        $errors = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame(['rule' => TableTaxRule::NAME, 'reason' => 'notPriced', 'type' => 'fee', 'forId' => $item->forId], ApiTestCase::withoutTags($errors[0]['context']));
    }

    public function test_a_refused_code_is_the_payers_answer_and_is_not_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PriceQuotes::class);

        $this->assertRefusal(RefusalCode::CodeRefused, $this->quoteOrRefusal([$this->item(InvoiceLineType::Fee, 1000)], code: 'NO-SUCH-CODE'));

        $this->assertSame([], $log->entries());
    }

    public function test_a_discount_comes_off_before_tax(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $code = $this->pricing->shareCode(250000);

        [$line] = $this->quote([$this->item(InvoiceLineType::Fee, 2000, $class->key)], code: strtolower($code->code));

        $this->assertSame(-500, $line->adjustments[0]->amount->amount);
        $this->assertSame([DiscountCodeRule::NAME, 'A sample discount'], [$line->adjustments[0]->rule, $line->adjustments[0]->reason]);
        $this->assertSame(1500, $line->beforeTax()->amount);
        $this->assertSame([['Sales tax', 75000, 113]], $this->taxesOf($line));
    }

    public function test_an_amount_off_is_shared_by_price_never_given_to_a_donation_and_never_past_a_lines_price(): void
    {
        $code = $this->pricing->amountCode(new Money(1500, 'USD'), InvoiceLineType::Fee);
        $large = $this->pricing->amountCode(new Money(9000, 'USD'));

        $lines = $this->quote([$this->item(InvoiceLineType::Fee, 1000), $this->item(InvoiceLineType::Donation, 5000), $this->item(InvoiceLineType::Fee, 1000), $this->item(InvoiceLineType::Fee, 1000)], code: $code->code);
        $all = $this->quote([$this->item(InvoiceLineType::Fee, 1000), $this->item(InvoiceLineType::ClassSeat, 3000)], code: $large->code);

        $this->assertSame([500, 5000, 500, 500], array_map(static fn (PricedLine $line): int => $line->beforeTax()->amount, $lines));
        $this->assertSame([0, 0], array_map(static fn (PricedLine $line): int => $line->beforeTax()->amount, $all));
    }

    public function test_an_amount_off_on_one_item_at_two_positions_comes_off_once(): void
    {
        $code = $this->pricing->amountCode(new Money(1500, 'USD'));
        $seat = $this->item(InvoiceLineType::ClassSeat, 1000);

        $lines = $this->quote(array_fill(0, 2, $seat), code: $code->code);

        $this->assertSame([-750, -750], array_map(static fn (PricedLine $line): int => $line->adjustments[0]->amount->amount, $lines));
        $this->assertSame(500, array_sum(array_map(static fn (PricedLine $line): int => $line->beforeTax()->amount, $lines)));
    }

    public function test_an_amount_off_across_taxed_lines_and_one_outside_their_class_is_the_same_in_either_order(): void
    {
        $taxed = $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);
        $untaxed = $this->pricing->taxClass(taxed: false);
        $code = $this->pricing->amountCode(new Money(1001, 'USD'));
        $large = $this->item(InvoiceLineType::Fee, 5000, $taxed->key);
        $small = $this->item(InvoiceLineType::Fee, 3000, $taxed->key);
        $outside = $this->item(InvoiceLineType::Fee, 2000, $untaxed->key);

        foreach ([[$large, $small, $outside], [$outside, $small, $large]] as $order) {
            $byLine = [];
            foreach ($this->quote($order, code: $code->code) as $line) {
                $byLine[$line->item->forId] = $line;
            }

            // 1001 off 10000: 500.5, 300.3 and 200.2 rounded down, and the odd cent to the largest line.
            $this->assertSame([4499, 2700, 1800], [$byLine[$large->forId]->beforeTax()->amount, $byLine[$small->forId]->beforeTax()->amount, $byLine[$outside->forId]->beforeTax()->amount]);
            // 6% of 44.99 is 2.6994 and 1.5% is 0.67485; of 27.00, 1.62 and 0.405, half up.
            $this->assertSame([['County', 15000, 67], ['State', 60000, 270]], $this->taxesOf($byLine[$large->forId]));
            $this->assertSame([['County', 15000, 41], ['State', 60000, 162]], $this->taxesOf($byLine[$small->forId]));
            $this->assertSame([], $byLine[$outside->forId]->taxes);
            $this->assertSame([8999, 540, 9539], [
                array_sum(array_map(static fn (PricedLine $line): int => $line->beforeTax()->amount, $byLine)),
                array_sum(array_map(static fn (PricedLine $line): int => $line->tax()->amount, $byLine)),
                array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $byLine)),
            ]);
        }
    }

    public function test_line_order_does_not_decide_the_tax_when_an_amount_off_meets_mixed_classes(): void
    {
        $taxed = $this->pricing->taxClass(['Sales tax' => 75000]);
        $untaxed = $this->pricing->taxClass(taxed: false);
        $code = $this->pricing->amountCode(new Money(2000, 'USD'));
        $seat = $this->item(InvoiceLineType::ClassSeat, 5000, $untaxed->key);
        $fee = $this->item(InvoiceLineType::Fee, 2000, $taxed->key);

        foreach ([[$seat, $fee], [$fee, $seat]] as $order) {
            $byLine = [];
            foreach ($this->quote($order, code: $code->code) as $line) {
                $byLine[$line->item->forId] = $line;
            }

            $this->assertSame([3571, 1429], [$byLine[$seat->forId]->beforeTax()->amount, $byLine[$fee->forId]->beforeTax()->amount]);
            $this->assertSame([['Sales tax', 75000, 107]], $this->taxesOf($byLine[$fee->forId]));
        }
    }

    public function test_between_lines_of_equal_price_line_order_does_not_decide_the_tax_of_an_amount_off(): void
    {
        $taxed = $this->pricing->taxClass(['Sales tax' => 75000]);
        $untaxed = $this->pricing->taxClass(taxed: false);
        $code = $this->pricing->amountCode(new Money(1001, 'USD'));
        $taxedLine = new DueItem(InvoiceLineType::Fee, 'sampleA'.$this->ids->next()->value, 'A sample line', new Money(1000, 'USD'), taxClassKey: $taxed->key);
        $untaxedLine = new DueItem(InvoiceLineType::Fee, 'sampleB'.$this->ids->next()->value, 'A sample line', new Money(1000, 'USD'), taxClassKey: $untaxed->key);

        foreach ([[$taxedLine, $untaxedLine], [$untaxedLine, $taxedLine]] as $order) {
            $byLine = [];
            foreach ($this->quote($order, code: $code->code) as $line) {
                $byLine[$line->item->forId] = $line;
            }

            // 1001 off 2000: 500.5 each rounded down, and the odd cent to the line whose own facts come
            // first, sampleA, whatever its position: 10.00 less 5.01 is 4.99, and 7.5% of it is 0.37425.
            $this->assertSame([499, 500], [$byLine[$taxedLine->forId]->beforeTax()->amount, $byLine[$untaxedLine->forId]->beforeTax()->amount]);
            $this->assertSame([['Sales tax', 75000, 37]], $this->taxesOf($byLine[$taxedLine->forId]));
            $this->assertSame([], $byLine[$untaxedLine->forId]->taxes);
        }
    }

    public function test_a_code_is_refused_alike_when_unknown_used_up_ended_for_another_or_for_nothing_asked(): void
    {
        [$payer] = $this->signedIn();
        $usedUp = $this->pricing->shareCode(usesAllowed: 1);
        $this->claim($usedUp->code, $payer, 'sampleOrderOne');
        $ended = $this->pricing->endedCode($this->fixture->day(-5), $this->fixture->day(-1));
        [$other] = $this->signedIn();
        $forAnother = $this->pricing->shareCode(forPersonId: $other->public_id);
        $forMemberships = $this->pricing->shareCode(type: InvoiceLineType::MembershipTerm);
        $item = $this->item(InvoiceLineType::Fee, 1000);

        $answers = [];
        foreach (['NO-SUCH-CODE', $usedUp->code, $ended->code, $forAnother->code, $forMemberships->code] as $code) {
            $answer = $this->quoteOrRefusal([$item], code: $code, payer: $payer->public_id);
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::CodeRefused, $answer->code);
            $answers[] = [$answer->message, $answer->devMessage, $answer->fields];
        }
        $this->assertCount(1, array_unique(array_map('serialize', $answers)), 'A stranger learns nothing of which.');
        $this->assertIsArray($this->quoteOrRefusal([$item], code: $forAnother->code, payer: $other->public_id));
    }

    public function test_a_code_for_one_use_each_is_refused_to_a_payer_who_used_it_and_priced_for_another(): void
    {
        [$first] = $this->signedIn();
        [$second] = $this->signedIn();
        $code = $this->pricing->shareCode(usesPerPerson: 1);
        $this->claim($code->code, $first, 'sampleOrderTwo');
        $item = $this->item(InvoiceLineType::Fee, 1000);

        $this->assertRefusal(RefusalCode::CodeRefused, $this->quoteOrRefusal([$item], code: $code->code, payer: $first->public_id));
        $this->assertIsArray($this->quoteOrRefusal([$item], code: $code->code, payer: $second->public_id));
    }

    public function test_an_item_in_another_currency_is_refused(): void
    {
        $this->assertRefusal(RefusalCode::CurrencyRefused, $this->quoteOrRefusal([new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(1000, 'EUR'))]));
    }

    public function test_until_the_currency_is_set_nothing_is_priced(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, SystemSettings::DEFAULT_ORGANIZATION_CURRENCY);

        $this->assertRefusal(RefusalCode::CurrencyRefused, $this->quoteOrRefusal([$this->item(InvoiceLineType::Fee, 1000)]));
    }

    public function test_a_rule_that_throws_refuses_the_quote_and_nothing_is_written(): void
    {
        $throwing = new class implements PriceRule
        {
            /**
             * The rule's name.
             */
            #[\Override]
            public function name(): string
            {
                return 'sampleBroken';
            }

            /**
             * It always throws.
             *
             * @param  DueItem  $item  The line.
             * @param  int  $position  The line's position.
             * @param  PriceRequest  $request  The request.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
            {
                throw new \RuntimeException('The sample rule cannot read what it needs.');
            }
        };
        $this->app->instance(PricingRules::class, new PricingRules([$throwing], [$this->app->make(TableTaxRule::class)]));
        $this->app->forgetInstance(PriceQuotes::class);
        $entries = $this->auditEntries();

        $answer = DB::transaction(fn (): array|Refusal => $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$this->item(InvoiceLineType::Fee, 1000)], $this->fixture->day(0))));

        $this->assertRefusal(RefusalCode::PriceUnavailable, $answer);
        $this->assertSame($entries, $this->auditEntries());
    }

    public function test_a_rule_that_answers_an_adjustment_in_another_currency_refuses_the_quote(): void
    {
        $foreign = new class implements PriceRule
        {
            /**
             * The rule's name.
             */
            #[\Override]
            public function name(): string
            {
                return 'sampleForeign';
            }

            /**
             * It always takes an amount off in another currency than the line's.
             *
             * @param  DueItem  $item  The line.
             * @param  int  $position  The line's position.
             * @param  PriceRequest  $request  The request.
             */
            #[\Override]
            public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
            {
                return PriceVerdict::priced([new PriceAdjustment(new Money(-100, 'EUR'), 'A sample amount off', 'sampleForeign')]);
            }
        };
        $this->app->instance(PricingRules::class, new PricingRules([$foreign], [$this->app->make(TableTaxRule::class)]));
        $this->app->forgetInstance(PriceQuotes::class);

        $this->assertRefusal(RefusalCode::PriceUnavailable, $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$this->item(InvoiceLineType::Fee, 1000)], $this->fixture->day(0))));
    }

    public function test_quoting_twice_answers_the_same_and_writes_nothing(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $item = $this->item(InvoiceLineType::Fee, 1000, $class->key);
        $entries = $this->auditEntries();
        $claims = DB::table('discount_redemptions')->count();

        $first = $this->quote([$item], code: $code->code);
        $second = $this->quote([$item], code: $code->code);

        $this->assertEquals($first, $second);
        $this->assertSame([$entries, $claims], [$this->auditEntries(), DB::table('discount_redemptions')->count()]);
    }

    /**
     * A thing to bill.
     *
     * @param  InvoiceLineType  $type  Its type.
     * @param  int  $amount  Its list price, in cents.
     * @param  ?string  $taxClassKey  The class its line is set apart in.
     */
    private function item(InvoiceLineType $type, int $amount, ?string $taxClassKey = null): DueItem
    {
        return new DueItem($type, 'sample'.$this->ids->next()->value, 'A sample line', new Money($amount, 'USD'), taxClassKey: $taxClassKey);
    }

    /**
     * The priced lines of a quote that must price.
     *
     * @param  list<DueItem>  $items  The things.
     * @param  ?string  $day  The day; today when null.
     * @param  ?string  $code  The code.
     * @return list<PricedLine>
     */
    private function quote(array $items, ?string $day = null, ?string $code = null): array
    {
        $answer = $this->quoteOrRefusal($items, $day, $code);
        $this->assertIsArray($answer, $answer instanceof Refusal ? $answer->devMessage : '');

        return $answer;
    }

    /**
     * What a quote answers.
     *
     * @param  list<DueItem>  $items  The things.
     * @param  ?string  $day  The day; today when null.
     * @param  ?string  $code  The code.
     * @param  ?string  $payer  The payer's public id.
     * @return list<PricedLine>|Refusal
     */
    private function quoteOrRefusal(array $items, ?string $day = null, ?string $code = null, ?string $payer = null): array|Refusal
    {
        return $this->app->make(PriceQuotes::class)->quote(new PriceRequest($items, $day ?? $this->fixture->day(0), $payer, $code));
    }

    /**
     * A line's taxes as name, rate and amount, by name.
     *
     * @param  PricedLine  $line  The line.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function taxesOf(PricedLine $line): array
    {
        $taxes = [];
        foreach ($line->taxes as $tax) {
            $taxes[] = [$tax->name, $tax->rateMillionths, $tax->amount->amount];
        }

        return $taxes;
    }

    /**
     * Claim a use of a code for an order, as ordering a charge does.
     *
     * @param  string  $code  The code.
     * @param  Person  $payer  Who pays.
     * @param  string  $order  The order's reference.
     */
    private function claim(string $code, Person $payer, string $order): void
    {
        $claimed = DB::transaction(fn (): DiscountRedemption|Refusal => $this->app->make(DiscountRedemptions::class)->claim($code, $payer, new ClaimingOrder(ClaimingOrderType::EventRegistration, $order.$this->ids->next()->value), $this->fixture->day(0)));
        $this->assertNotInstanceOf(Refusal::class, $claimed);
    }

    /**
     * That an answer is a refusal of a code.
     *
     * @param  RefusalCode  $code  The code.
     * @param  list<PricedLine>|Refusal  $answer  The answer.
     */
    private function assertRefusal(RefusalCode $code, array|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
