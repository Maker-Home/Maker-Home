<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Items\IncludedUnits;
use App\Services\Items\RecurringItemDues;
use App\Services\People\HouseholdService;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemTaken;
use App\Support\Ledger\DueItem;
use App\Support\Refusal;
use Database\Fixtures\RecurringItemFixture;

/**
 * A take of an item a plan includes units of (docs/design.md SVC-11, SVC-2, PAY-16): a take with room
 * charges nothing, raises no invoice and writes one span under the row, to the earlier of the term's end
 * and the membership's last paid day; the take after the last unit is charged as any take. A Family plan's
 * units are the household's, whoever takes them and in either order. A person who leaves the plan keeps an
 * included unit, which still counts against the membership, and a change of the household's payer
 * changes nothing. An assignment with room is included whatever it says of a charge. The preview says what
 * a take is included with and totals nothing. A person not in good standing has no room.
 */
final class IncludedUnitsTakeTest extends IncludedUnitsTestCase
{
    public function test_a_take_with_room_charges_nothing_and_runs_to_the_membership_s_last_paid_day_and_the_one_after_the_last_unit_is_charged(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member, $membership] = $this->onPlan($plan);
        $row = $this->stored(ItemIncludedUnit::class)->where('item_id', $item->id)->sole();
        [, $as] = $this->signedIn(person: $member);

        $first = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.includedWith.type', 'plan')->assertJsonPath('recurringItem.includedWith.plan.id', $plan->public_id)
            ->assertJsonPath('recurringItem.paidThrough', $this->dayOf(20))->assertJsonPath('recurringItem.graceEndsOn', $this->dayOf(34));
        $second = $this->take($member, $item);
        $third = $this->take($member, $item);

        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'An included take raises no invoice; the charged one does.');
        foreach ([$this->stored(RecurringItem::class)->where('public_id', $first->json('recurringItem.id'))->sole(), $second->holding] as $included) {
            $this->assertInstanceOf(RecurringItem::class, $included);
            $periods = $this->periodsOf($included);
            $this->assertCount(1, $periods);
            $this->assertSame([$this->dayOf(0), $this->dayOf(20), null, $row->id, $membership->id], [$periods[0]->starts_on, $periods[0]->ends_on, $periods[0]->invoice_line_id, $periods[0]->item_included_unit_id, $periods[0]->membership_id], 'One span under the row, to the membership\'s last paid day, which is before the term\'s end.');
        }
        $this->assertNull($second->charge);
        $this->assertInstanceOf(Charge::class, $third->charge, 'The take after the last included unit is charged as any take.');
        $this->assertGreaterThan(0, $third->charge->amount);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_a_family_s_units_are_the_household_s_whoever_takes_them_and_in_either_order(): void
    {
        foreach ([['adult', 'payer', 'adult'], ['payer', 'adult', 'payer']] as $order) {
            $plan = $this->fixture->plan(4);
            $item = $this->including($plan, 2);
            $family = $this->family($plan);

            $taken = array_map(fn (string $who): ItemTaken => $this->take($family[$who], $item), $order);

            $this->assertSame([true, true, false], array_map(static fn (ItemTaken $take): bool => $take->charge === null, $taken), 'The first two are included and the third is charged.');
            $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $family['payer']->id)->count(), 'The household\'s payer is charged once.');
        }
    }

    public function test_a_person_who_leaves_the_plan_keeps_the_unit_and_it_counts_against_the_membership_to_the_end_of_its_term(): void
    {
        $plan = $this->fixture->plan(4);
        $item = $this->including($plan, 1);
        $family = $this->family($plan);
        $kept = $this->take($family['adult'], $item);
        $this->assertNull($kept->charge);

        $this->assertTrue($this->app->make(HouseholdService::class)->remove($family['household'], $family['adult']));
        $further = $this->take($family['payer'], $item);

        $this->assertInstanceOf(Charge::class, $further->charge, 'The leaver\'s unit still counts against the membership.');
        $this->assertInstanceOf(RecurringItem::class, $kept->holding);
        $this->assertSame($this->dayOf(20), $this->paidThroughOf($kept->holding), 'The unit stays the leaver\'s, uncharged, to the end of its term.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $family['adult']->id)->count());

        $this->paidAgain($family['membership'], 50, 21);
        $this->onDay(21);
        $this->cover();

        $this->assertSame($this->dayOf(20), $this->paidThroughOf($kept->holding), 'On the leaver\'s next due day the unit is not covered.');
        $this->assertNull($this->app->make(IncludedUnits::class)->roomFor($item, $family['payer'], $this->dayOf(21)), 'Through its grace the unit keeps its place.');
        $this->onDay(35);
        $this->assertNotNull($this->app->make(IncludedUnits::class)->roomFor($item, $family['payer'], $this->dayOf(35)), 'Once its grace has passed, the room is the family\'s again.');
    }

    public function test_a_change_of_the_household_s_payer_changes_nothing_of_the_room_or_the_included_holdings(): void
    {
        $plan = $this->fixture->plan(4);
        $item = $this->including($plan, 2);
        $family = $this->family($plan);
        $holding = $this->take($family['adult'], $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->savedFake($family['adult'], $this->plugin);

        $this->assertTrue($this->app->make(HouseholdService::class)->changePayer($family['household'], $family['adult']));

        $this->assertSame($this->dayOf(20), $this->paidThroughOf($holding));
        $this->assertNull($this->take($family['payer'], $item)->charge, 'One unit is still free to the household.');
        $this->assertInstanceOf(Charge::class, $this->take($family['payer'], $item)->charge, 'And then none.');
        $this->onDay(21);
        foreach ([$family['payer'], $family['adult']] as $payer) {
            $this->assertNotContains($holding->public_id, array_map(static fn (DueItem $due): string => $due->forId, $this->dues()->itemsDue($payer->public_id, $this->dayOf(21), MembershipBiller::Here)), 'Nothing of it is billed to either payer.');
        }
    }

    public function test_an_assignment_with_room_is_included_whatever_it_says_of_a_charge(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$member] = $this->onPlan($plan);
        [$admin, $as] = $this->signedIn([Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.includedWith.plan.id', $plan->public_id);
        $given = $this->writer()->take(new ItemTake($member, $this->yearly($item), $admin, RecurringItemFixture::shown($this->writer(), $member, $this->yearly($item), true, true), true, true, 'A gift.'));

        $this->assertNotInstanceOf(Refusal::class, $given);
        $this->assertNotNull($given->holding);
        $this->assertNotNull($this->periodsOf($given->holding)[0]->item_included_unit_id, 'Given without charge, it is still under the row.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_the_preview_says_what_a_take_is_included_with_and_totals_nothing_and_without_room_it_is_as_before(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        [, $as] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/previewTake';
        $body = ['itemPriceId' => $this->yearly($item)->public_id];

        $this->callOperation('POST', $path, $body, $as)->assertStatus(200)->assertJsonPath('includedWith.type', 'plan')->assertJsonPath('includedWith.plan.name', $plan->name)
            ->assertJsonPath('endsOn', $this->dayOf(20))->assertJsonPath('total.amount', 0)->assertJsonPath('priceBeforeTax.amount', 0)->assertJsonPath('charges', false);
        $this->take($member, $item);
        $this->callOperation('POST', $path, $body, $as)->assertStatus(200)->assertJsonPath('includedWith', null)->assertJsonPath('charges', true);
    }

    public function test_a_person_not_in_good_standing_has_no_room(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        $inGrace = $this->stored(Person::class)->whereKey($this->fixture->inGrace($plan)->person_id)->sole();

        $this->assertNull($this->app->make(IncludedUnits::class)->roomFor($item, $inGrace, $this->dayOf(0)));
        $this->assertSame([], $this->app->make(IncludedUnits::class)->covering($item, $inGrace, $this->dayOf(0)));
    }

    /**
     * The holdings as the billing schedule asks them.
     */
    private function dues(): RecurringItemDues
    {
        return $this->app->make(RecurringItemDues::class);
    }
}
