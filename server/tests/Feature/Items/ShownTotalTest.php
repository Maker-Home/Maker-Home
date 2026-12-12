<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * A renewal and a take charge only the total their caller was shown (docs/design.md EVT-40, PAY-16,
 * SVC-4, SVC-11), the clock stopped: each sends `expectedTotal`, the total `yours.renewal` or the take's
 * preview gave, and where what the call would charge now is not that amount, to the minor unit and in its
 * currency, it is refused `priceChanged` with the new total, and nothing is written, held or charged. A
 * renewal read before midnight and pressed after it; a renewal read free whose room another take used; a
 * take whose included room an admin took off after its preview; an amount off by one, or in another
 * currency, or missing; a free renewal sent 0, in any currency; a donation of a chosen amount, and that
 * amount changed without a new preview; a personal token held the same way; a renewal offered by the read
 * exactly where the caller's press would charge, and a free one offered to a holder who does not pay; and a
 * repeat with one idempotency key.
 */
final class ShownTotalTest extends IncludedUnitsTestCase
{
    /** The price of a year of the item. */
    private const int YEARLY = 6000;

    public function test_a_renewal_read_before_midnight_and_pressed_after_it_is_refused_with_the_new_total_and_then_charged_it(): void
    {
        [$member, $holding] = $this->lapsed();
        $midnight = CarbonImmutable::instance($this->app->make(MembershipDays::class)->startOf($this->dayOf(26)));
        $this->travelTo($midnight->subMinute());
        [, $own] = $this->signedIn(person: $member);
        $shown = $this->shownRenewal($holding->public_id, $own);
        $this->assertSame($this->cost($holding), $shown['expectedTotal']['amount']);

        $this->travelTo($midnight->addMinute());
        $now = $this->cost($holding);
        $this->assertNotSame($shown['expectedTotal']['amount'], $now, 'The prorated days moved on at midnight.');
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $shown), $member, $holding, $now);

        $this->renew($holding, $own, $this->total($now))->assertStatus(202)->assertJsonPath('charge.amount.amount', $now);
        $this->assertSame($now, $this->stored(InvoiceLine::class)->where('for_record', $holding->public_id)->where('type', InvoiceLineType::ItemTerm->value)->sole()->amount);
    }

    public function test_a_renewal_read_free_whose_room_another_take_used_is_refused_with_the_prorated_total(): void
    {
        [$member, $holding, $item, $plan] = $this->lapsed();
        $this->setIncluded($item, [$plan->public_id => 1]);
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        $shown = $this->shownRenewal($holding->public_id, $own);
        $this->assertSame(0, $shown['expectedTotal']['amount'], 'Free, with room on the row.');

        $taken = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $own), $own)->assertStatus(202)->assertJsonPath('charge', null);
        $this->assertNotNull($taken->json('recurringItem.includedWith'), 'The take used the room.');

        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $shown), $member, $holding, $this->cost($holding));
    }

    public function test_a_free_renewal_sent_0_goes_through_and_an_amount_missing_off_by_one_or_in_another_currency_is_refused(): void
    {
        [$member, $holding] = $this->lapsed();
        [$other, $free, $freeItem, $otherPlan] = $this->lapsed();
        $this->setIncluded($freeItem, [$otherPlan->public_id => 1]);
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        [, $asOther] = $this->signedIn(person: $other);
        $cost = $this->cost($holding);

        $this->renew($holding, $own, [])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $this->total($cost - 1)), $member, $holding, $cost);
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $this->total($cost + 1)), $member, $holding, $cost);
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $this->total($cost, 'EUR')), $member, $holding, $cost);
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $own, $this->total(0)), $member, $holding, $cost);

        $this->assertPriceChanged(fn (): TestResponse => $this->renew($free, $asOther, $this->total(1)), $other, $free, 0);
        $this->renew($free, $asOther, $this->total(0, 'EUR'))->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.state', 'active');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $other->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $other->id)->count());
    }

    public function test_a_take_whose_included_room_an_admin_took_off_after_its_preview_is_refused_and_then_charged_the_new_total(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        [, $own] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $own);
        $this->assertSame(0, $body['expectedTotal']['amount'], 'The preview gives it free, included with the plan.');

        $this->setIncluded($item, []);
        $after = $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $own);
        $total = $after['expectedTotal']['amount'];
        $this->assertGreaterThan(0, $total);
        $charges = $this->stored(Charge::class)->count();
        $this->callOperation('POST', $path, $body, $own)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')
            ->assertJsonPath('error.total', ['amount' => $total, 'currency' => 'USD'])->assertJsonPath('error.message', 'This costs $'.number_format($total / 100, 2).'. Check the amount and try again.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'Nothing is held.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is raised.');
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged.');
        $this->assertSame(6, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'No unit is held.');

        $this->callOperation('POST', $path, $after, $own)->assertStatus(202)->assertJsonPath('charge.amount.amount', $total);
    }

    public function test_a_donation_of_a_chosen_amount_goes_through_and_that_amount_changed_without_a_new_preview_is_refused(): void
    {
        $giver = $this->member();
        [, $as] = $this->signedIn(person: $giver);
        $once = $this->items->term($this->items->donation(once: null, monthly: 300), ItemPriceTerm::Once);
        $path = '/api/v1/people/'.$giver->public_id.'/recurringItems/take';
        $body = $this->shownTake($giver->public_id, ['itemPriceId' => $once->public_id, 'amount' => 1234], $as);
        $this->assertSame(['amount' => 1234, 'currency' => 'USD'], ApiTestCase::withoutTags($body['expectedTotal']));

        $this->callOperation('POST', $path, [...$body, 'amount' => 1300], $as)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 1300);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $giver->id)->count(), 'Nothing is raised.');
        $this->callOperation('POST', $path, $body, $as)->assertStatus(202)->assertJsonPath('charge.amount.amount', 1234);
    }

    public function test_a_personal_token_is_held_to_the_amount_shown_as_a_signed_in_person_is(): void
    {
        [$member, $holding, $item] = $this->lapsed();
        $this->onDay(25);
        [, $token] = $this->signedInWithPersonalToken(person: $member);
        $cost = $this->cost($holding);
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $take = $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $token);
        $this->assertGreaterThan(0, $take['expectedTotal']['amount']);

        $this->renew($holding, $token, [])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->callOperation('POST', $path, ['itemPriceId' => $take['itemPriceId']], $token)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->assertPriceChanged(fn (): TestResponse => $this->renew($holding, $token, $this->total($cost - 1)), $member, $holding, $cost);
        $this->callOperation('POST', $path, [...$take, 'expectedTotal' => $this->total($take['expectedTotal']['amount'] + 1)['expectedTotal']], $token)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged');

        $this->renew($holding, $token, $this->total($cost))->assertStatus(202)->assertJsonPath('charge.amount.amount', $cost);
        $this->work();
        $this->callOperation('POST', $path, $take, $token)->assertStatus(202)->assertJsonPath('charge.amount.amount', $take['expectedTotal']['amount']);
    }

    public function test_the_read_offers_a_renewal_that_would_charge_only_where_the_press_would_and_a_free_one_to_a_holder_who_does_not_pay(): void
    {
        $plan = $this->fixture->plan(3);
        $item = $this->including($plan, 2);
        $family = $this->family($plan);
        [$payer, $adult] = [$family['payer'], $family['adult']];
        $holding = $this->holdings->taken($adult, $this->yearly($item), $payer)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($family['membership'], 50, 21);
        $this->setIncluded($item, []);
        $this->onDay(25);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asPayer] = $this->signedIn(person: $payer);
        $cost = $this->cost($holding);

        $this->read($holding, $asAdult)->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal', null);
        $this->read($holding, $asPayer)->assertJsonPath('yours.renewal.total.amount', $cost);
        // Shown none that charges, the price is told first; sent the price, the charge is refused.
        $this->renew($holding, $asAdult, $this->total(0))->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $cost);
        $this->renew($holding, $asAdult, $this->total($cost))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'The press agrees: nothing is charged.');

        $this->setIncluded($item, [$plan->public_id => 2]);
        $this->read($holding, $asAdult)->assertJsonPath('yours.renewal.charges', false)->assertJsonPath('yours.renewal.total.amount', 0);
        $this->renew($holding, $asAdult, $this->shownRenewal($holding->public_id, $asAdult))->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.state', 'active');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_holder_who_may_not_charge_is_told_the_price_before_the_payer_s_credit_and_the_payer_the_amount_after_it(): void
    {
        $plan = $this->fixture->plan(3);
        $item = $this->including($plan, 2);
        $family = $this->family($plan);
        [$payer, $adult] = [$family['payer'], $family['adult']];
        $holding = $this->holdings->taken($adult, $this->yearly($item), $payer)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($family['membership'], 50, 21);
        $this->setIncluded($item, []);
        $this->onDay(25);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asPayer] = $this->signedIn(person: $payer);
        $cost = $this->cost($holding);
        $credit = intdiv($cost, 2);
        $this->assertGreaterThan(0, $credit);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($payer, new Money($credit, 'USD'), 'Goodwill.')));

        $this->renew($holding, $asAdult, $this->total(0))->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $cost);
        $this->renew($holding, $asAdult, $this->total($cost - $credit))->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $cost);
        $this->renew($holding, $asPayer, $this->total(0))->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $cost - $credit);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_refused_press_is_tried_afresh_with_its_key_and_a_repeat_after_it_went_through_answers_the_first_answer(): void
    {
        [$member, $holding] = $this->lapsed();
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        $headers = [...$own, 'Idempotency-Key' => 'renew-'.$this->unknownId()->value];
        $this->freshKeyForEachWrite = false;
        $cost = $this->cost($holding);

        $this->renew($holding, $headers, $this->total($cost - 1))->assertStatus(409)->assertJsonPath('error.code', 'priceChanged');
        $paid = $this->renew($holding, $headers, $this->total($cost))->assertStatus(202);
        $this->renew($holding, $headers, $this->total($cost))->assertStatus(202)->assertJsonPath('charge.id', $paid->json('charge.id'));
        $this->renew($holding, $headers, $this->total($cost - 1))->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Charged once.');
    }

    /**
     * Hold a press refused `priceChanged` with the total the call would charge, in the words of every such
     * refusal, with no line raised, no span recorded and nothing charged.
     *
     * @param  \Closure(): TestResponse<Response>  $press  The press.
     * @param  Person  $payer  Who would pay.
     * @param  RecurringItem  $holding  The holding.
     * @param  int  $total  What the call would charge, in minor units.
     */
    private function assertPriceChanged(\Closure $press, Person $payer, RecurringItem $holding, int $total): void
    {
        $charges = $this->stored(Charge::class)->count();
        $periods = count($this->periodsOf($holding));
        $press()->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total', ['amount' => $total, 'currency' => 'USD'])
            ->assertJsonPath('error.message', 'This costs $'.number_format($total / 100, 2).'. Check the amount and try again.');
        $this->work();
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count(), 'Nothing is raised.');
        $this->assertCount($periods, $this->periodsOf($holding), 'Nothing is recorded.');
    }

    /**
     * A unit included with a plan whose row was then taken off: its holder on the plan, paid on to day
     * fifty, with a saved method; its included term ends on day twenty, and its item's grace on day
     * thirty-four.
     *
     * @return array{0: Person, 1: RecurringItem, 2: Item, 3: Plan}
     */
    private function lapsed(): array
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->holdings->taken($member, $this->items->term($item, PlanTerm::Yearly))->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);

        return [$member, $holding, $item, $plan];
    }

    /**
     * What renewing a holding today costs, from today to the day before its next billing day, prorated.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function cost(RecurringItem $holding): int
    {
        $today = $this->app->make(MembershipDays::class)->today();
        $billingDay = new BillingDay($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->counted_from);
        $whole = new Term($billingDay, PlanTerm::Yearly, $billingDay->onOrBefore($today));

        return Proration::partTerm($whole, $today, new Money(self::YEARLY, 'USD'))->amount->amount;
    }

    /**
     * A body that sends an amount as shown.
     *
     * @param  int  $amount  The amount, in minor units.
     * @param  string  $currency  Its currency.
     * @return array{expectedTotal: array{amount: int, currency: string}}
     */
    private function total(int $amount, string $currency = 'USD'): array
    {
        return ['expectedTotal' => ['amount' => $amount, 'currency' => $currency]];
    }

    /**
     * Renew a holding through the operation.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    private function renew(RecurringItem $holding, array $headers, array $body): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/renew', $body, $headers);
    }

    /**
     * Read a holding through the operation.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(RecurringItem $holding, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $headers)->assertStatus(200);
    }
}
