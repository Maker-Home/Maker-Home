<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The uses of a discount code (docs/design.md PAY-17; the plan's decision 11): a use is claimed in the
 * transaction that orders a charge and stands or falls with it; one order claims once; of two orders that
 * claim the last use the second is refused when it is ordered; a released use is free again; and a merge
 * of two people moves the payer of a claim and the person a code is for.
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
     * @param  string  $order  The order's reference.
     */
    private function claim(string $code, Person $payer, string $order): DiscountRedemption|Refusal
    {
        return DB::transaction(fn (): DiscountRedemption|Refusal => $this->redemptions->claim($code, $payer, $order, $this->fixture->day(0)));
    }

    /**
     * A reference of an order no other test uses.
     */
    private function order(): string
    {
        return 'sampleCharge'.$this->ids->next()->value;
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
}
