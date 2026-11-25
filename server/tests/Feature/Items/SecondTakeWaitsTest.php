<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\Households;
use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Payments\ChargeWorker;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemTaken;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A second take of the same item for the same person waits for the first one's charge (docs/design.md
 * SVC-2, PAY-16): while the charge a take or an assignment ordered is not settled, a second takeItem or
 * assignItem of the same item for the same person, sent with another idempotency key, is refused as
 * `paymentUnderWay` with words to the caller, and raises no invoice, orders no charge and holds no unit.
 * A first charge holds a second take up in each state that is not settled, ordered, sent or pending, and
 * once it succeeds, fails or is settled by hand, the second is taken as any take is. For a price paid once
 * the words to a payer buying for a second member of the household name their own first payment, and an
 * admin giving an item to a member another pays for is told of the payer's by name where they may see the
 * payer, and of none where they may not, or where the payer changed after they were checked against them. Another item, another
 * person, and a take that orders no charge are never held up; the same key is answered as the first call
 * was; and a caller without the permission is refused as before.
 */
final class SecondTakeWaitsTest extends RecurringItemsTestCase
{
    private const string BUY_AGAIN = "You can't buy this again until your first payment for it has gone through.";

    /** The permissions of an admin who assigns an item that is charged, or given without charge. */
    private const array ASSIGNER = [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyInvoiceAdjustmentCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];

    public function test_each_pair_of_a_take_and_an_assignment_is_refused_while_the_first_charge_is_under_way(): void
    {
        [, $admin] = $this->signedIn(self::ASSIGNER);
        foreach ([['take', 'take'], ['take', 'assign'], ['assign', 'take'], ['assign', 'assign']] as [$first, $second]) {
            $member = $this->member();
            [, $as] = $this->signedIn(person: $member);
            $item = $this->items->item();
            $this->items->unit($item);
            $this->items->unit($item);
            $term = $this->yearly($item);
            $this->send($first, $member, $term, $as, $admin)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
            $invoices = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count();

            $words = $second === 'take' ? self::BUY_AGAIN : "You can't give {$member->display_name} this again until their first payment for it has gone through.";
            $this->send($second, $member, $term, $as, $admin)->assertStatus(409)
                ->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', $words);

            $this->assertSame($invoices, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), "{$first} then {$second}: no invoice is raised.");
            $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), "{$first} then {$second}: no charge is ordered.");
            $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), "{$first} then {$second}: nothing more is held.");
            $this->assertSame(1, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), "{$first} then {$second}: the stock is as it was.");
        }
    }

    public function test_a_second_take_of_a_price_paid_once_waits_for_the_first_charge(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $once = $this->items->term($this->items->soldOnce(once: 900), ItemPriceTerm::Once);
        $this->take($member, $once, $as)->assertStatus(202);

        $this->take($member, $once, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', self::BUY_AGAIN);

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
    }

    public function test_a_first_charge_in_each_state_not_settled_holds_a_second_take_up(): void
    {
        // Ordered last: the worker would send an ordered charge of an earlier turn.
        foreach ([PaymentsChargeState::Sending, PaymentsChargeState::Pending, PaymentsChargeState::Ordered] as $state) {
            $member = $this->member($state === PaymentsChargeState::Pending ? 'pending' : 'succeeded');
            [, $as] = $this->signedIn(person: $member);
            $term = $this->yearly($this->items->item(numbered: false));
            $this->take($member, $term, $as)->assertStatus(202);
            if ($state !== PaymentsChargeState::Ordered) {
                $this->company->actsWithoutAnswering = $state === PaymentsChargeState::Sending ? ['chargeSavedMethod'] : [];
                $this->work();
                $this->company->actsWithoutAnswering = [];
            }
            $this->assertSame($state, $this->stored(Charge::class)->where('person_id', $member->id)->sole()->state);

            $this->take($member, $term, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', self::BUY_AGAIN);

            $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), "{$state->value}: no second charge is ordered.");
        }
    }

    public function test_a_stuck_charge_settled_by_hand_lets_the_second_take_through(): void
    {
        $member = $this->member('pending');
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);
        $this->work();
        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertSame(PaymentsChargeState::Pending, $charge->state);
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();

        $settled = DB::transaction(fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($charge, null, null));
        $this->assertInstanceOf(Charge::class, $settled);
        $this->assertSame(PaymentsChargeState::Failed, $settled->state);

        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_a_payer_buying_a_price_paid_once_for_a_second_member_of_the_household_is_told_of_their_own_first_payment(): void
    {
        $once = $this->items->term($this->items->soldOnce(once: 900), ItemPriceTerm::Once);
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $this->take($family['adult'], $once, $asPayer)->assertStatus(202);

        $this->take($family['minor'], $once, $asPayer)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', self::BUY_AGAIN);
    }

    public function test_an_admin_giving_an_item_to_a_member_another_pays_for_is_told_of_the_payers_first_payment_by_name(): void
    {
        [, $admin] = $this->signedIn(self::ASSIGNER);
        $term = $this->yearly($this->items->item(numbered: false));
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        $assign = fn (): TestResponse => $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $family['adult']->public_id, 'itemPriceId' => $term->public_id], $admin), $admin);
        $assign()->assertStatus(202);

        $assign()->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')
            ->assertJsonPath('error.message', "You can't give {$family['adult']->display_name} this again until {$family['payer']->display_name}'s first payment for it has gone through.");
    }

    public function test_an_admin_who_may_not_see_the_payer_is_not_told_their_name(): void
    {
        [$by] = $this->signedIn(self::ASSIGNER);
        $term = $this->yearly($this->items->item(numbered: false));
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        $first = $this->writer()->take(new ItemTake($family['adult'], $term, $by, RecurringItemFixture::shown($this->writer(), $family['adult'], $term, true), true));
        $this->assertInstanceOf(ItemTaken::class, $first);
        $this->assertInstanceOf(Charge::class, $first->charge);

        $refused = $this->writer()->take(new ItemTake($family['adult'], $term, $by, RecurringItemFixture::shown($this->writer(), $family['adult'], $term, true), true));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame("You can't give {$family['adult']->display_name} this again until the first payment for it has gone through.", $refused->message);
        $this->assertStringNotContainsString($family['payer']->display_name, $refused->message);
    }

    public function test_a_payer_changed_after_the_admin_was_checked_against_them_is_not_named(): void
    {
        [$by] = $this->signedIn(self::ASSIGNER);
        $term = $this->yearly($this->items->item(numbered: false));
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        $first = $this->writer()->take(new ItemTake($family['adult'], $term, $by, RecurringItemFixture::shown($this->writer(), $family['adult'], $term, true), true, shownPayerKey: $family['payer']->id));
        $this->assertInstanceOf(ItemTaken::class, $first);
        $later = $this->member();
        $households = $this->app->make(Households::class);
        $this->assertNotInstanceOf(Refusal::class, $households->add($family['household'], $later));
        $this->assertTrue($households->changePayer($family['household'], $later));

        // Checked against the payer as they were; the take reads the payer anew under the item's lock.
        $refused = $this->writer()->take(new ItemTake($family['adult'], $term, $by, RecurringItemFixture::shown($this->writer(), $family['adult'], $term, true), true, shownPayerKey: $family['payer']->id));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame("You can't give {$family['adult']->display_name} this again until the first payment for it has gone through.", $refused->message);
        $this->assertStringNotContainsString($later->display_name, $refused->message);
    }

    public function test_once_the_first_charge_has_succeeded_the_second_is_taken(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->work();

        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->assertSame(2, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count(), 'The item is held twice.');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_once_the_first_charge_has_failed_the_second_is_the_first(): void
    {
        $member = $this->member('neverWorks');
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item();
        $this->items->unit($item);
        $term = $this->yearly($item);
        $this->take($member, $term, $as)->assertStatus(202);

        $this->work();

        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count(), 'The failed take holds nothing.');
        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count());
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'The second take holds the unit.');
    }

    public function test_another_item_and_another_person_are_not_held_up(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $other = $this->member();
        [, $asOther] = $this->signedIn(person: $other);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->take($member, $this->yearly($this->items->item(numbered: false)), $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->take($other, $term, $asOther)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');

        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $other->id)->count());
    }

    public function test_a_take_that_orders_no_charge_is_not_held_up_and_holds_nothing_up(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn(self::ASSIGNER);
        $free = $this->yearly($this->items->item(yearly: 0, numbered: false));
        $this->take($member, $free, $as)->assertStatus(202)->assertJsonPath('charge', null);
        $this->take($member, $free, $as)->assertStatus(202)->assertJsonPath('charge', null);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');

        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'], $admin), $admin)
            ->assertStatus(202)->assertJsonPath('charge', null);

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_the_same_key_sent_again_is_answered_as_the_first_call_was(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $headers);
        $first = $this->callOperation('POST', $path, $body, $headers)->assertStatus(202);

        $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)
            ->assertJsonPath('recurringItem.id', $first->json('recurringItem.id'))->assertJsonPath('charge.id', $first->json('charge.id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_a_caller_without_the_permission_is_refused_as_before(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $without] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $without), $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.recurringItem.create');
    }

    /**
     * Take the item, or assign it, as one of the pair says.
     *
     * @param  string  $how  `take` for the member's own take, `assign` for the admin's assignment.
     * @param  Person  $member  The person it is for.
     * @param  ItemPrice  $term  The price.
     * @param  array<string, string>  $as  The member's headers.
     * @param  array<string, string>  $admin  The admin's headers.
     * @return TestResponse<Response>
     */
    private function send(string $how, Person $member, ItemPrice $term, array $as, array $admin): TestResponse
    {
        return $how === 'take'
            ? $this->take($member, $term, $as)
            : $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $admin), $admin);
    }

    /**
     * The member's own take of an item, with a fresh idempotency key.
     *
     * @param  Person  $member  The person who takes it.
     * @param  ItemPrice  $term  The price.
     * @param  array<string, string>  $as  Their headers.
     * @return TestResponse<Response>
     */
    private function take(Person $member, ItemPrice $term, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $as), $as);
    }
}
