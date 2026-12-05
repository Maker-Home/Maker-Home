<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Purchases\Purchase;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Registrations\Registrations;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;

/**
 * A holder of an affiliation registering for a class (docs/design.md PAY-17, MEM-23, EVT-3): the discount that
 * applies by itself takes its share off the seat and the materials of the person registered; a typed code
 * that takes less leaves that price and is not claimed, and one that takes more applies and is claimed; a
 * walk-in code's read shows the holder's price; a parent's purchase for a child who holds the affiliation prices
 * the child's seat at the holder's price, and the parent's own at the list price. The totals are untaxed.
 */
final class AffiliationDiscountRegistrationTest extends EventWalkInsTestCase
{
    private PricingFixture $pricing;

    private AffiliationType $affiliationType;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->forgetInstance(Registrations::class);
        // The totals here are untaxed, and the table of which class each type of line is in is shared by
        // the run, so every type is put in no class, whatever an earlier test put it in.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
        $this->affiliationType = $this->pricing->affiliationType();
        $this->pricing->affiliationDiscount($this->affiliationType, 200000);
    }

    public function test_a_holder_registers_at_the_holders_price_and_another_member_at_the_list_price(): void
    {
        $event = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $holder = $this->holding($this->member());

        $this->registerWith($holder, $event, null)->assertStatus(201)->assertJsonPath('charge.amount.amount', 3040);
        $this->registerWith($this->member(), $event, null)->assertStatus(201)->assertJsonPath('charge.amount.amount', 3800);
    }

    public function test_a_smaller_typed_code_leaves_the_holders_price_unclaimed_and_a_bigger_one_applies_and_is_claimed(): void
    {
        $smaller = $this->pricing->shareCode(100000);
        $bigger = $this->pricing->shareCode(500000);

        $this->registerWith($this->holding($this->member()), $this->twoPriceClass(member: 3000, materials: 800), null, ['code' => $smaller->code])
            ->assertStatus(201)->assertJsonPath('charge.amount.amount', 3040);
        $this->registerWith($this->holding($this->member()), $this->twoPriceClass(member: 3000, materials: 800), null, ['code' => $bigger->code])
            ->assertStatus(201)->assertJsonPath('charge.amount.amount', 1900);

        $this->assertSame([0, 1], [$this->claimsOf($smaller), $this->claimsOf($bigger)]);
    }

    public function test_a_walk_in_codes_read_shows_the_holders_price(): void
    {
        $event = $this->twoPriceClass(member: 3000, materials: 800);
        $holder = $this->holding($this->member());
        $code = $this->code($event);

        $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $holder)[1])
            ->assertStatus(200)->assertJsonPath('amountDue.amount', 3040);
    }

    public function test_a_parents_purchase_prices_a_holding_childs_seat_at_the_holders_price(): void
    {
        $event = $this->openClass(seats: 4, member: 2500, nonmember: 2500);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        $this->holding($child);
        [, $as] = $this->signedIn(person: $guardian);

        $forChild = $this->buy($event, ['attends' => false, 'attendeeIds' => [$child->public_id]], $as)->assertStatus(201);
        $forParent = $this->buy($event, ['attends' => true], $as)->assertStatus(201);

        $this->assertSame([2000, 2500], [$this->totalOf((string) $forChild->json('purchase.id')), $this->totalOf((string) $forParent->json('purchase.id'))]);
    }

    /**
     * A person given the affiliation.
     *
     * @param  Person  $person  The person.
     */
    private function holding(Person $person): Person
    {
        $this->pricing->recordAffiliation($person, $this->affiliationType, $this->people->withSignIn());

        return $person;
    }

    /**
     * A purchase's total as stored.
     *
     * @param  string  $purchaseId  Its public id.
     */
    private function totalOf(string $purchaseId): int
    {
        return $this->stored(Purchase::class)->where('public_id', $purchaseId)->sole()->total_amount;
    }

    /**
     * How many claims of a code are not released.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function claimsOf(DiscountCode $code): int
    {
        return DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count();
    }
}
