<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Credit;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Items\ItemUnits;
use App\Services\Items\ItemWaitlistNotices;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemWaitlistSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The waitlist of an extra item (docs/design.md SVC-10): a unit that frees is offered to the first entry
 * whose person is in good standing, for that entry alone, and is free to nobody else meanwhile; an offer
 * taken ends the entry as accepted once its charge has paid it, while a charge declined or dropped leaves
 * the entry and its offer standing; one that runs out is counted, told and passed on, and its entry keeps
 * its place and is refused `offerRanOut`; leaving with an offer passes it on at once; a merge keeps the
 * earlier entry; and every path that takes or frees a unit locks the item first.
 */
final class ItemWaitlistTest extends ItemWaitlistsTestCase
{
    /** @var list<string> The statements that took a row's lock, in the order they ran. */
    private array $locksTaken = [];

    public function test_a_unit_added_is_offered_to_the_first_in_good_standing_and_is_free_to_nobody_else(): void
    {
        $item = $this->fullItem();
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $first = $this->member();
        $second = $this->member();
        $stranger = $this->member();
        $early = $this->joined($item, $first);
        $passedOver = $this->joinedWhileGood($item, $lapsed);
        $late = $this->joined($item, $second);

        $this->items->unit($item);

        $this->assertNotNull($this->fresh($early)->offer_expires_at);
        $this->assertNull($this->fresh($passedOver)->offer_expires_at, 'A person not in good standing is passed over.');
        $this->assertNull($this->fresh($late)->offer_expires_at);
        $this->assertSame(1, $this->offeredHooks($early));
        $this->assertSame([ItemWaitlistNotices::OFFERED], $this->noticesOf($early));
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'The unit offered is free to nobody else.');
        $this->assertSame(3, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('waitlistLength'));
        $refused = $this->writer()->take(new ItemTake($stranger, $this->yearly($item), $stranger, RecurringItemFixture::shown($this->writer(), $stranger, $this->yearly($item))));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoUnitFree, $refused->code);
        $refusedToo = $this->writer()->take(new ItemTake($second, $this->yearly($item), $second, RecurringItemFixture::shown($this->writer(), $second, $this->yearly($item))));
        $this->assertInstanceOf(Refusal::class, $refusedToo);
        $this->assertSame(RefusalCode::NoUnitFree, $refusedToo->code, 'A person waiting further down is not offered it.');

        $taken = $this->holdings->taken($first, $this->yearly($item));
        $this->assertNull($this->fresh($early)->ended_at, 'While its charge is on its way the entry stands.');
        $this->work();
        $this->runJob();

        $entry = $this->fresh($early);
        $this->assertSame('accepted', $entry->ended_as?->value);
        $this->assertSame($taken->holding?->id, $entry->recurring_item_id);
        $this->assertNull($entry->offer_expires_at);
        $this->assertSame(2, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('waitlistLength'));
    }

    public function test_a_keys_assignment_to_the_person_offered_ends_their_entry_naming_the_key(): void
    {
        $this->freezeTime();
        $item = $this->fullItem();
        $member = $this->member();
        $entry = $this->joined($item, $member);
        $this->items->unit($item);
        $this->assertNotNull($this->fresh($entry)->offer_expires_at);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], KeysAlone::headers($made)), KeysAlone::headers($made))->assertStatus(202);
        $this->assertNull($this->fresh($entry)->ended_at, 'While the assignment\'s charge is on its way the entry stands.');
        $this->work();
        $this->runJob();

        $ended = $this->fresh($entry);
        $this->assertSame(['accepted', null, $made->key->id], [$ended->ended_as?->value, $ended->ended_by_person_id, $ended->ended_by_integration_key_id]);
        KeyColumnChecks::assertHeld($this, $this->app, 'item_waitlist_entries', $ended->id, 'ended', $member->id);
    }

    public function test_an_offer_that_runs_out_is_counted_told_and_passed_on_and_its_entry_keeps_its_place(): void
    {
        $item = $this->fullItem();
        $first = $this->member();
        $second = $this->member();
        $early = $this->joined($item, $first);
        $late = $this->joined($item, $second);
        $this->items->unit($item);
        $until = $this->fresh($early)->offer_expires_at;
        $this->assertNotNull($until);

        $this->travelTo(CarbonImmutable::instance($until)->subSecond());
        $this->runJob();
        $this->assertSame(0, $this->fresh($early)->offers_missed, 'An offer still live is left alone.');
        $this->travelTo(CarbonImmutable::instance($until)->addSecond());
        $this->runJob();
        $this->runJob();

        $missed = $this->fresh($early);
        $this->assertNull($missed->ended_at);
        $this->assertNull($missed->offer_expires_at);
        $this->assertSame(1, $missed->offers_missed);
        $this->assertSame([ItemWaitlistNotices::OFFERED, ItemWaitlistNotices::PASSED], $this->noticesOf($early));
        $this->assertNotNull($this->fresh($late)->offer_expires_at, 'The unit passes to the next person waiting.');
        $this->assertSame(1, $this->offeredHooks($late));
        $refused = $this->writer()->take(new ItemTake($first, $this->yearly($item), $first, RecurringItemFixture::shown($this->writer(), $first, $this->yearly($item))));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::OfferRanOut, $refused->code);
        [, $as] = $this->signedIn(person: $first);
        $this->callOperation('GET', '/api/v1/itemWaitlistEntries/'.$early->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'waiting')->assertJsonPath('position', 1)->assertJsonPath('offerExpiresAt', null);
    }

    public function test_leaving_with_an_offer_declines_it_and_passes_it_on_at_once(): void
    {
        $item = $this->fullItem();
        $first = $this->member();
        $second = $this->member();
        $early = $this->joined($item, $first);
        $late = $this->joined($item, $second);
        $this->items->unit($item);

        $left = DB::transaction(fn (): ItemWaitlistEntry => $this->waitlists()->leave($early, ActedBy::person($first)));

        $this->assertSame('left', $left->ended_as?->value);
        $this->assertSame($first->id, $left->ended_by_person_id);
        $this->assertSame(0, $this->fresh($early)->offers_missed, 'Saying no is no missed offer.');
        $this->assertNotNull($this->fresh($late)->offer_expires_at);
        $this->assertSame(DB::transaction(fn (): ItemWaitlistEntry => $this->waitlists()->leave($early, ActedBy::person($first)))->ended_at?->format('U.u'), $left->ended_at?->format('U.u'), 'Leaving again answers it as it stands.');
    }

    public function test_a_unit_found_empty_is_offered_and_the_offered_person_takes_it(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $this->holdings->brought($this->people->person(), $this->yearly($item), $unit, -20);
        $member = $this->member();
        $entry = $this->joined($item, $member);

        $released = DB::transaction(fn (): object => $this->writer()->confirmEmpty($unit, ActedBy::system()));

        $this->assertNotInstanceOf(Refusal::class, $released);
        $this->assertNotNull($this->fresh($entry)->offer_expires_at);
        $taken = $this->holdings->taken($member, $this->yearly($item));
        $this->assertSame($unit->id, $taken->holding?->item_unit_id);
        $this->work();
        $this->runJob();
        $this->assertSame('accepted', $this->fresh($entry)->ended_as?->value);
    }

    public function test_a_declined_take_keeps_the_entry_and_its_offer_and_another_card_takes_the_unit_inside_it(): void
    {
        $item = $this->fullItem();
        $failing = $this->member('neverWorks');
        $next = $this->member();
        $early = $this->joined($item, $failing);
        $late = $this->joined($item, $next);
        $this->items->unit($item);
        $offered = $this->fresh($early)->offer_expires_at;

        $declined = $this->holdings->taken($failing, $this->yearly($item));
        $this->work();
        $this->runJob();

        $kept = $this->fresh($early);
        $this->assertSame([null, $offered?->format('U.u'), 0], [$kept->ended_at, $kept->offer_expires_at?->format('U.u'), $kept->offers_missed], 'A declined card keeps the place and the offer.');
        $this->assertNotNull($this->stored(RecurringItem::class)->whereKey($declined->holding?->id)->sole()->undone_at);
        $this->assertNull($this->fresh($late)->offer_expires_at, 'The unit is still held for the person offered it.');

        $this->savedFake($failing, $this->plugin, 'succeeded');
        $paid = $this->holdings->taken($failing, $this->yearly($item));
        $this->work();
        $this->runJob();

        $ended = $this->fresh($early);
        $this->assertSame(['accepted', $paid->holding?->id, $failing->id], [$ended->ended_as?->value, $ended->recurring_item_id, $ended->ended_by_person_id]);
        $this->assertNull($this->fresh($late)->offer_expires_at, 'The unit is taken.');
    }

    public function test_an_offer_whose_take_s_charge_is_on_its_way_is_not_passed_when_its_time_runs(): void
    {
        $item = $this->fullItem();
        $member = $this->member();
        $early = $this->joined($item, $member);
        $this->items->unit($item);
        $until = $this->fresh($early)->offer_expires_at;
        $this->assertNotNull($until);
        $this->holdings->taken($member, $this->yearly($item));

        $this->travelTo(CarbonImmutable::instance($until)->addSecond());
        $this->runJob();

        $held = $this->fresh($early);
        $this->assertSame([null, 0], [$held->ended_at, $held->offers_missed], 'The charge decides it, not the clock.');
        $this->assertSame([ItemWaitlistNotices::OFFERED], $this->noticesOf($early), 'Nobody is told the offer passed.');
    }

    public function test_a_unit_taken_with_its_charge_on_its_way_is_counted_once_so_a_second_offer_is_still_taken(): void
    {
        $item = $this->fullItem();
        $first = $this->member();
        $second = $this->member();
        $early = $this->joined($item, $first);
        $late = $this->joined($item, $second);
        $this->items->unit($item);
        $this->items->unit($item);
        $this->assertNotNull($this->fresh($early)->offer_expires_at);
        $this->assertNotNull($this->fresh($late)->offer_expires_at, 'Two units, two offers.');

        $this->holdings->taken($first, $this->yearly($item));
        $this->assertNull($this->fresh($early)->ended_at, 'The first take\'s charge is still on its way.');
        $taken = $this->writer()->take(new ItemTake($second, $this->yearly($item), $second, RecurringItemFixture::shown($this->writer(), $second, $this->yearly($item))));

        $this->assertNotInstanceOf(Refusal::class, $taken, 'The second person takes the unit offered to them.');
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'));
    }

    public function test_a_take_paid_part_by_credit_and_part_by_a_charge_ends_the_entry_once_the_charge_has_paid(): void
    {
        $item = $this->fullItem();
        $member = $this->member();
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, $this->ledgerRows->money(1000), 'A sample credit.')));
        $early = $this->joined($item, $member);
        $this->items->unit($item);

        $taken = $this->holdings->taken($member, $this->yearly($item));
        $this->assertInstanceOf(Charge::class, $taken->charge);
        $this->assertNull($this->fresh($early)->ended_at, 'The credit came off, and the rest is still on its way.');
        $this->work();
        $this->runJob();

        $this->assertSame(['accepted', $taken->holding?->id], [$this->fresh($early)->ended_as?->value, $this->fresh($early)->recurring_item_id]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member), 'The credit was spent on the take.');
    }

    public function test_a_dropped_take_keeps_the_entry_and_its_offer(): void
    {
        $item = $this->fullItem();
        $member = $this->member(null);
        $method = $this->savedFake($member, $this->plugin, 'succeeded');
        $early = $this->joined($item, $member);
        $this->items->unit($item);

        $this->holdings->taken($member, $this->yearly($item));
        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();
        $this->runJob();

        $kept = $this->fresh($early);
        $this->assertSame([null, 0], [$kept->ended_at, $kept->offers_missed]);
        $this->assertNotNull($kept->offer_expires_at);
    }

    public function test_an_offer_that_runs_out_after_a_decline_is_passed_on_and_the_entry_keeps_its_place(): void
    {
        $item = $this->fullItem();
        $failing = $this->member('neverWorks');
        $next = $this->member();
        $early = $this->joined($item, $failing);
        $late = $this->joined($item, $next);
        $this->items->unit($item);
        $until = $this->fresh($early)->offer_expires_at;
        $this->assertNotNull($until);
        $this->holdings->taken($failing, $this->yearly($item));
        $this->work();

        $this->travelTo(CarbonImmutable::instance($until)->addSecond());
        $this->runJob();

        $missed = $this->fresh($early);
        $this->assertSame([null, null, 1], [$missed->ended_at, $missed->offer_expires_at, $missed->offers_missed]);
        $this->assertNotNull($this->fresh($late)->offer_expires_at, 'The unit passes to the next person waiting.');
        $refused = $this->writer()->take(new ItemTake($failing, $this->yearly($item), $failing, RecurringItemFixture::shown($this->writer(), $failing, $this->yearly($item))));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::OfferRanOut, $refused->code);
    }

    public function test_joining_is_refused_while_a_unit_is_free_and_for_an_item_with_no_units(): void
    {
        $member = $this->member();
        $open = $this->items->item();
        $this->items->unit($open);
        $plain = $this->items->item(numbered: false);
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $full = $this->fullItem();

        $this->assertRefused(RefusalCode::ItemNotFull, $this->waitlists()->join($open, $member));
        $this->assertRefused(RefusalCode::ItemNotNumbered, $this->waitlists()->join($plain, $member));
        $this->assertRefused(RefusalCode::NotInGoodStanding, $this->waitlists()->join($full, $lapsed));
        $entry = $this->joined($full, $member);
        $this->assertSame($entry->id, $this->joined($full, $member)->id, 'An entry that stands is answered as it is.');
        $this->assertSame(1, $this->stored(ItemWaitlistEntry::class)->where('person_id', $member->id)->count());
    }

    public function test_a_merge_keeps_the_earlier_entry_and_moves_the_person(): void
    {
        $item = $this->fullItem();
        $kept = $this->member();
        $merged = $this->member();
        $first = $this->joined($item, $merged);
        $second = $this->joined($item, $kept);

        $this->assertInstanceOf(Person::class, DB::transaction(fn (): object => $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept)));

        $this->assertNull($this->fresh($first)->ended_at, 'The earlier of the two stands, whoever held it.');
        $this->assertSame($kept->id, $this->fresh($first)->person_id);
        $this->assertSame('left', $this->fresh($second)->ended_as?->value);
        $this->assertSame($kept->id, $this->fresh($second)->person_id);
    }

    public function test_every_path_that_takes_or_frees_a_unit_locks_the_item_first(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $this->holdings->brought($this->people->person(), $this->yearly($item), $unit, -20);
        $member = $this->member();
        $other = $this->member();

        $paths = [
            'join' => fn (): object => $this->waitlists()->join($item, $member),
            'confirm empty' => fn (): object => $this->writer()->confirmEmpty($unit, ActedBy::system()),
            'take' => fn (): object => $this->writer()->take(new ItemTake($member, $this->yearly($item), $member, RecurringItemFixture::shown($this->writer(), $member, $this->yearly($item)))),
            'join again' => fn (): object => $this->waitlists()->join($item, $other),
            'add a unit' => fn (): object => $this->app->make(ItemUnits::class)->add($item, 'A'.bin2hex(random_bytes(3)), 'The rack'),
            'leave' => fn (): object => $this->waitlists()->leave($this->stored(ItemWaitlistEntry::class)->where('person_id', $other->id)->sole(), ActedBy::person($other)),
            'job' => fn (): int => $this->waitlists()->runAll(),
        ];
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains(strtolower($query->sql), 'for update')) {
                $this->locksTaken[] = strtolower($query->sql);
            }
        });
        foreach ($paths as $name => $path) {
            $this->locksTaken = [];
            $result = DB::transaction($path);
            $this->assertNotInstanceOf(Refusal::class, $result, $name);
            $taken = $this->takenLocks();
            $this->assertNotSame([], $taken, "The path {$name} takes a lock.");
            $this->assertStringContainsString('from "items"', $taken[0] ?? '', "The path {$name} locks the service first.");
        }
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
        $this->assertSame(2, $this->stored(ItemUnit::class)->where('item_id', $item->id)->count());
    }

    public function test_the_length_of_an_offer_is_a_setting(): void
    {
        // The offer's end is read against the clock again after it is made, so the clock stands still.
        $this->freezeTime();
        $this->settings->set(ItemWaitlistSettings::OFFER_SECONDS, 3600);
        $item = $this->fullItem();
        $entry = $this->joined($item, $this->member());

        $this->items->unit($item);

        $this->assertSame(CarbonImmutable::now()->addHour()->getTimestamp(), $this->fresh($entry)->offer_expires_at?->getTimestamp());
        $this->assertSame(259_200, ItemWaitlistSettings::DEFAULT_OFFER_SECONDS, 'Three days at first.');
    }

    /**
     * The statements that took a row's lock since the list was last emptied.
     *
     * @return list<string>
     */
    private function takenLocks(): array
    {
        return $this->locksTaken;
    }

    /**
     * A person who was in good standing when they joined, and is not now.
     *
     * @param  Item  $item  The item.
     * @param  Person  $person  The person, not in good standing now.
     */
    private function joinedWhileGood(Item $item, Person $person): ItemWaitlistEntry
    {
        $entry = new ItemWaitlistEntry(['item_id' => $item->id, 'person_id' => $person->id, 'offer_expires_at' => null, 'offers_missed' => 0, 'ended_at' => null, 'ended_as' => null, 'ended_by_person_id' => null, 'recurring_item_id' => null]);
        DB::transaction(static fn (): bool => $entry->save());

        return $entry;
    }

    /**
     * That an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code.
     * @param  object  $result  The answer.
     */
    private function assertRefused(RefusalCode $code, object $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
