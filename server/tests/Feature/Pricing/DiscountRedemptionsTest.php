<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\People\PersonMerger;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The uses of a discount code (docs/design.md PAY-17; the plan's decision 11): a use is claimed in the
 * transaction that orders a charge and stands or falls with it; one order claims once; of two orders that
 * claim the last use the second is refused when it is ordered; a released use is free again; an order
 * that asks a price is not counted against itself; a claim whose order is no longer live stops counting
 * with nothing swept; and a merge of two people moves the payer of a claim and the person a code is for.
 */
final class DiscountRedemptionsTest extends PricingTestCase
{
    private DiscountRedemptions $redemptions;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->redemptions = $this->app->make(DiscountRedemptions::class);
    }

    public function test_the_same_order_claiming_twice_uses_the_code_once(): void
    {
        $payer = $this->people->person();
        $code = $this->pricing->shareCode(usesAllowed: 2);
        $order = $this->order();

        $first = $this->claim($code->code, $payer, $order);
        $second = $this->claim(strtolower($code->code), $payer, $order);

        $this->assertInstanceOf(DiscountRedemption::class, $first);
        $this->assertInstanceOf(DiscountRedemption::class, $second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $this->uses($code));
    }

    public function test_a_claim_rolled_back_with_its_order_leaves_no_use(): void
    {
        $payer = $this->people->person();
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $entries = $this->auditEntries();

        try {
            DB::transaction(function () use ($code, $payer): never {
                $this->assertInstanceOf(DiscountRedemption::class, $this->redemptions->claim($code->code, $payer, $this->order(), $this->fixture->day(0)));

                throw new \RuntimeException('The order failed to be written.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->count());
        $this->assertSame($entries, $this->auditEntries());
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $payer, $this->order()), 'The use is still there to claim.');
    }

    public function test_of_two_orders_that_claim_the_last_use_the_second_is_refused_and_a_release_frees_it(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $firstOrder = $this->order();

        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $this->people->person(), $firstOrder));
        $refused = $this->claim($code->code, $this->people->person(), $this->order());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::CodeRefused, $refused->code);
        $this->assertSame(1, $this->uses($code));

        $this->assertSame(1, DB::transaction(fn (): int => $this->redemptions->release($firstOrder)));
        $this->assertSame(0, DB::transaction(fn (): int => $this->redemptions->release($firstOrder)), 'A second release changes nothing.');
        $this->assertSame(0, $this->uses($code));
        $this->assertInstanceOf(Refusal::class, $this->claim($code->code, $this->people->person(), $firstOrder), 'An order whose claim was released does not claim again.');
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $this->people->person(), $this->order()));
    }

    public function test_a_claim_is_judged_by_every_limit_of_the_code(): void
    {
        $payer = $this->people->person();
        $other = $this->people->person();
        $perPerson = $this->pricing->shareCode(usesPerPerson: 1);
        $forOne = $this->pricing->shareCode(forPersonId: $payer->public_id);
        $ended = $this->pricing->endedCode($this->fixture->day(-3), $this->fixture->day(-1));

        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($perPerson->code, $payer, $this->order()));
        $this->assertInstanceOf(Refusal::class, $this->claim($perPerson->code, $payer, $this->order()));
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($perPerson->code, $other, $this->order()));
        $this->assertInstanceOf(Refusal::class, $this->claim($forOne->code, $other, $this->order()));
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($forOne->code, $payer, $this->order()));
        $this->assertInstanceOf(Refusal::class, $this->claim($ended->code, $payer, $this->order()));
        $this->assertInstanceOf(Refusal::class, $this->claim('NO-SUCH-CODE', $payer, $this->order()));
    }

    public function test_a_claim_or_a_release_outside_a_transaction_throws(): void
    {
        $code = $this->pricing->shareCode();

        try {
            $this->redemptions->claim($code->code, $this->people->person(), $this->order(), $this->fixture->day(0));
            $this->fail('A claim outside a transaction was made.');
        } catch (\LogicException) {
        }
        $this->expectException(\LogicException::class);
        $this->redemptions->release($this->order());
    }

    public function test_an_order_that_claimed_the_last_use_is_priced_as_before_its_claim_and_no_other_is(): void
    {
        $payer = $this->people->person();
        $oneUse = $this->pricing->shareCode(usesAllowed: 1);
        $onceEach = $this->pricing->shareCode(usesPerPerson: 1);
        $order = $this->order();

        foreach ([$oneUse, $onceEach] as $code) {
            $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $payer, $order));

            $own = $this->quote($code->code, $payer, $order);
            $this->assertIsArray($own, 'The asking order\'s own claim is not counted.');
            $this->assertSame(-250, $own[0]->adjustments[0]->amount->amount);
            $this->assertIsArray($this->quote($code->code, $payer, $order), 'Pricing again answers the same.');
            $this->assertInstanceOf(Refusal::class, $this->quote($code->code, $payer, $this->order()), 'Another order is refused.');
            $this->assertInstanceOf(Refusal::class, $this->quote($code->code, $payer), 'A quote of no order is refused.');
        }
    }

    public function test_a_claim_whose_order_is_no_longer_live_does_not_count(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $stranded = $this->order();
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $this->people->person(), $stranded));
        $this->assertInstanceOf(Refusal::class, $this->claim($code->code, $this->people->person(), $this->order()), 'While no part answers for the type, the claim counts.');
        $asked = [];
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::EventRegistration, static function (array $references) use ($stranded, &$asked): array {
            $asked[] = $references;

            return array_values(array_diff($references, [$stranded->reference]));
        });

        $this->assertSame(0, $this->uses($code));
        $this->assertIsArray($this->quote($code->code, $this->people->person()));
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $this->people->person(), $this->order()));
        $this->assertSame(1, $this->uses($code));
        $this->assertContains([$stranded->reference], $asked, 'The type is asked of its orders, all at once.');
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->where('order_reference', $stranded->reference)->whereNull('released_at')->count(), 'Nothing is swept.');
    }

    public function test_an_order_no_longer_live_never_claims_again_so_one_use_is_never_given_twice(): void
    {
        $payer = $this->people->person();
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $first = $this->order();
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $payer, $first));
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::EventRegistration, static fn (array $references): array => array_values(array_diff($references, [$first->reference])));
        $second = $this->order();
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $payer, $second));

        $again = $this->claim($code->code, $payer, $first);

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::CodeRefused, $again->code);
        $this->assertInstanceOf(Refusal::class, $this->quote($code->code, $payer, $first), 'Its price is refused the code as its claim is.');
        $this->assertSame(1, $this->uses($code));
    }

    public function test_a_price_asks_the_type_only_about_claims_that_could_tip_a_limit(): void
    {
        $payer = $this->people->person();
        $unlimited = $this->pricing->shareCode();
        $roomy = $this->pricing->shareCode(usesAllowed: 3, usesPerPerson: 2);
        $full = $this->pricing->shareCode(usesAllowed: 1);
        foreach ([$unlimited, $roomy, $full] as $code) {
            $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $payer, $this->order()));
        }
        $asked = [];
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::EventRegistration, static function (array $references) use (&$asked): array {
            $asked[] = $references;

            return $references;
        });

        $this->assertIsArray($this->quote($unlimited->code, $payer));
        $this->assertIsArray($this->quote($roomy->code, $payer));
        $this->assertSame([], $asked, 'No claim of a code with room under its limits is asked about.');
        $this->assertInstanceOf(Refusal::class, $this->quote($full->code, $payer));
        $this->assertCount(1, $asked, 'The claim that fills the limit is asked about.');
    }

    public function test_one_reference_of_two_types_is_two_orders(): void
    {
        $this->assertTrue((new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOne'))->is(new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOne')));
        $this->assertFalse((new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOne'))->is(new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleTwo')));
        $this->assertFalse((new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOne'))->is(null));
        $this->expectException(\InvalidArgumentException::class);
        new ClaimingOrder(ClaimingOrderType::EventRegistration, ' ');
    }

    public function test_a_merge_moves_the_payer_of_a_claim_and_the_person_a_code_is_for(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $code = $this->pricing->shareCode(forPersonId: $merged->public_id);
        $this->assertInstanceOf(DiscountRedemption::class, $this->claim($code->code, $merged, $this->order()));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('discount_redemptions')->where('person_id', $merged->id)->count());
        $this->assertSame(0, DB::table('discount_codes')->where('for_person_id', $merged->id)->count());
        $this->assertSame($kept->public_id, $this->app->make(DiscountCodes::class)->forPersonPublicId($this->stored(DiscountCode::class)->whereKey($code->id)->firstOrFail()));
        $this->assertSame(1, DB::table('discount_redemptions')->where('person_id', $kept->id)->where('discount_code_id', $code->id)->count());
    }

    /**
     * Claim a use in a transaction of its own, as ordering a charge does.
     *
     * @param  string  $code  The code as typed.
     * @param  Person  $payer  Who pays.
     * @param  ClaimingOrder  $order  The order.
     */
    private function claim(string $code, Person $payer, ClaimingOrder $order): DiscountRedemption|Refusal
    {
        return DB::transaction(fn (): DiscountRedemption|Refusal => $this->redemptions->claim($code, $payer, $order, $this->fixture->day(0)));
    }

    /**
     * An order, a registration, no other test uses.
     */
    private function order(): ClaimingOrder
    {
        return new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOrder'.$this->ids->next()->value);
    }

    /**
     * How many times a code is used.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function uses(DiscountCode $code): int
    {
        return $this->app->make(DiscountCodes::class)->usesOf([$code])[$code->id];
    }

    /**
     * What a quote of one fee of 10.00 with a code answers.
     *
     * @param  string  $code  The code.
     * @param  Person  $payer  Who would pay.
     * @param  ?ClaimingOrder  $order  The order that asks; null for none.
     * @return list<PricedLine>|Refusal
     */
    private function quote(string $code, Person $payer, ?ClaimingOrder $order = null): array|Refusal
    {
        $item = new DueItem(InvoiceLineType::Fee, 'sample'.$this->ids->next()->value, 'A sample fee', new Money(1000, 'USD'));

        return $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$item], $this->fixture->day(0), $payer->public_id, $code, $order));
    }
}
