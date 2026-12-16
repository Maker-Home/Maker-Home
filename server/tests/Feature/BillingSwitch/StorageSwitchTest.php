<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Services\Items\RecurringItems;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\MembershipDetails;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Switching storage the store billed to this system (docs/design.md MIG-28, PAY-33, SEC-59, API-22),
 * with the clock stopped: a tote brought by the count is never billed here while the store bills it, and
 * once switched it is billed from the day after its last day paid at the store and never before; switched
 * twice, it is written once, and a repeat under the same idempotency key answers the first; one that has
 * ended is refused and stays with the store. An integration key given the permission switches and the
 * trail names the key; a key or a person without it is refused; a personal token switches as its person;
 * a holder the caller may not see is answered not found; a switch asks a recent reauthentication.
 */
final class StorageSwitchTest extends StorageSwitchTestCase
{
    public function test_a_switched_tote_is_billed_from_the_day_after_its_last_day_paid_at_the_store_and_never_before(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $tote = $this->broughtTote($payer, MembershipDetails::addDays($today, 4));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);

        $this->switchStorage($tote, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $tote->public_id)->assertJsonPath('billedBy', 'here')->assertJsonPath('paidThrough', MembershipDetails::addDays($today, 4));

        $this->assertSame(MembershipBiller::Here, $this->rereadHolding($tote)->billed_by);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged at the switch.');
        for ($day = $today; $day <= MembershipDetails::addDays($today, 4); $day = MembershipDetails::addDays($day, 1)) {
            $this->onDay($day);
            $this->runSchedule();
            $this->assertSame([], $this->termsBilled($payer, $tote), "Nothing is billed on {$day}, a day paid at the store.");
        }
        $this->onDay(MembershipDetails::addDays($today, 5));
        $this->runSchedule();
        $this->runSchedule();

        $this->assertSame([[MembershipDetails::addDays($today, 5), self::MONTHLY]], $this->termsBilled($payer, $tote), 'Its first term here begins the day after its last day paid at the store, and is billed once.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Its card is charged once.');
    }

    public function test_a_tote_switched_after_the_store_charged_again_is_billed_from_the_day_after_the_store_s_new_day_and_never_twice(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $tote = $this->broughtTote($payer, MembershipDetails::addDays($today, -5));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $storeNow = MembershipDetails::addDays($today, 25);

        $this->switchStorage($tote, $as, $storeNow)->assertStatus(200)->assertJsonPath('paidThrough', $storeNow)->assertJsonPath('state', 'active');

        $this->assertSame([MembershipDetails::addDays($today, -4), $storeNow, null], $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $tote->id)->orderByDesc('id')->limit(1)->get(['starts_on', 'ends_on', 'invoice_line_id'])->map(static fn (RecurringItemPeriod $span): array => [$span->starts_on, $span->ends_on, $span->invoice_line_id])->sole(), 'The days the store took since the count are kept as paid there.');
        $this->assertSame(0, $this->stored(InvoiceLine::class)->where('for_record', $tote->public_id)->count(), 'The ledger gains nothing at the switch.');
        foreach ([0, 10, 25] as $after) {
            $this->onDay(MembershipDetails::addDays($today, $after));
            $this->runSchedule();
        }
        $this->assertSame([], $this->termsBilled($payer, $tote), 'No day the store took is billed here.');
        $this->onDay(MembershipDetails::addDays($storeNow, 1));
        $this->runSchedule();

        $this->assertSame([[MembershipDetails::addDays($storeNow, 1), self::MONTHLY]], $this->termsBilled($payer, $tote), 'A whole term from the day after the store\'s day.');
    }

    public function test_a_tote_switched_long_after_the_count_is_refused_until_its_store_day_is_brought_up_to_date(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $tote = $this->broughtTote($payer, MembershipDetails::addDays($today, -60));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $entries = $this->entriesOf($tote->public_id);

        $this->switchStorage($tote, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.paidThrough', 'You can\'t switch storage that isn\'t paid up at the store. Bring it up to date at the store first, or end it.');
        $this->assertSame([MembershipBiller::ImportSource, $entries], [$this->rereadHolding($tote)->billed_by, $this->entriesOf($tote->public_id)], 'Nothing changes.');

        $this->switchStorage($tote, $as, MembershipDetails::addDays($today, 10))->assertStatus(200)->assertJsonPath('state', 'active');
        $this->onDay(MembershipDetails::addDays($today, 11));
        $this->runSchedule();

        $this->assertSame([[MembershipDetails::addDays($today, 11), self::MONTHLY]], $this->termsBilled($payer, $tote), 'Billed here from the day after the store\'s day, not left to nobody.');
    }

    public function test_a_tote_switched_the_day_after_its_store_day_is_charged_here_that_day(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $tote = $this->broughtTote($payer, MembershipDetails::addDays($today, -1));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);

        $this->switchStorage($tote, $as)->assertStatus(200)->assertJsonPath('state', 'grace')->assertJsonPath('nextDueOn', $today);
        $this->runSchedule();
        $this->runSchedule();

        $this->assertSame([[$today, self::MONTHLY]], $this->termsBilled($payer, $tote), 'A whole term from the day after the store\'s day, charged once, at once.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_store_day_up_to_one_term_ahead_is_taken_and_one_past_it_is_refused(): void
    {
        $today = $this->billingToday();
        $limit = (new Term(new BillingDay($today), PlanTerm::Monthly, $today))->nextBillingDay();
        $words = 'The store bills a term at a time, so the day it is paid through can\'t be more than a term from today. Check the day and try again.';
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $past = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        $far = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        $entries = [$this->entriesOf($past->public_id), $this->entriesOf($far->public_id)];

        $this->switchStorage($past, $as, MembershipDetails::addDays($limit, 1))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.message', $words)->assertJsonPath('error.fields.paidThrough', $words);
        $this->switchStorage($far, $as, MembershipDetails::addDays($today, 900))->assertStatus(400)->assertJsonPath('error.fields.paidThrough', $words);
        $this->assertSame([MembershipBiller::ImportSource, MembershipBiller::ImportSource], [$this->rereadHolding($past)->billed_by, $this->rereadHolding($far)->billed_by]);
        $this->assertSame($entries, [$this->entriesOf($past->public_id), $this->entriesOf($far->public_id)], 'Nothing changes.');

        $this->switchStorage($past, $as, $limit)->assertStatus(200)->assertJsonPath('paidThrough', $limit)->assertJsonPath('nextDueOn', MembershipDetails::addDays($limit, 1));
    }

    public function test_a_store_day_before_the_one_the_count_recorded_is_refused(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $entries = $this->entriesOf($tote->public_id);
        $words = 'The day it is paid through can\'t be before '.CarbonImmutable::parse(MembershipDetails::addDays($today, 4))->format('l, F j, Y').', the day it was counted as paid through.';

        $this->switchStorage($tote, $as, MembershipDetails::addDays($today, 2))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.message', $words)->assertJsonPath('error.fields.paidThrough', $words);

        $this->assertSame([MembershipBiller::ImportSource, $entries], [$this->rereadHolding($tote)->billed_by, $this->entriesOf($tote->public_id)]);
    }

    public function test_a_tote_the_store_bills_is_never_billed_here(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $tote = $this->broughtTote($payer, MembershipDetails::addDays($today, 1));

        foreach ([1, 2, 3, 10] as $after) {
            $this->onDay(MembershipDetails::addDays($today, $after));
            $this->runSchedule();
        }

        $this->assertSame([], $this->termsBilled($payer, $tote));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(MembershipBiller::ImportSource, $this->rereadHolding($tote)->billed_by);
    }

    public function test_a_tote_switched_twice_is_written_once_and_a_repeat_answers_the_first(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $key = ['Idempotency-Key' => 'storage-repeat-'.self::idempotencyKey()];

        $first = $this->switchStorage($tote, [...$as, ...$key])->assertStatus(200)->json();
        $entries = $this->entriesOf($tote->public_id);
        $this->assertSame($first, $this->switchStorage($tote, [...$as, ...$key])->assertStatus(200)->json(), 'A repeat under the same key answers the first.');
        $this->switchStorage($tote, $as)->assertStatus(200)->assertJsonPath('billedBy', 'here');

        $this->assertSame($entries, $this->entriesOf($tote->public_id), 'A tote billed here already is answered as it is, and nothing is written.');
    }

    public function test_a_tote_that_has_ended_is_refused_and_stays_with_the_store(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, -2));
        $this->app->make(RecurringItems::class)->end($tote);
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $entries = $this->entriesOf($tote->public_id);

        $this->switchStorage($tote, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.message', 'You can\'t switch storage that has ended.')->assertJsonPath('error.fields.recurringItem', 'You can\'t switch storage that has ended.');

        $this->assertSame(MembershipBiller::ImportSource, $this->rereadHolding($tote)->billed_by);
        $this->assertSame($entries, $this->entriesOf($tote->public_id));
    }

    public function test_a_key_given_the_permission_switches_and_the_trail_names_the_key(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        $made = KeysAlone::make($this->app, $this->people, self::SWITCHES_STORAGE);

        $this->switchStorage($tote, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('billedBy', 'here');

        $this->assertSame(MembershipBiller::Here, $this->rereadHolding($tote)->billed_by);
        KeyActorChecks::assertActorIsTheKey($this, $tote->public_id, $made);
    }

    public function test_a_key_or_a_person_without_the_permission_is_refused_and_nothing_changes(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $this->switchStorage($tote, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->switchStorage($tote, $as)->assertStatus(403)->assertJsonPath('error.permission', 'money.billerSwitch.switchBiller');

        $this->assertSame(MembershipBiller::ImportSource, $this->rereadHolding($tote)->billed_by);
    }

    public function test_a_personal_token_switches_as_its_person(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        [$owner, $token] = $this->signedInWithPersonalToken(self::SWITCHES_STORAGE, KeyActorChecks::withFactor($this->app, $this->people));

        $this->switchStorage($tote, $token)->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_public_id', $tote->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$owner->public_id, null], [$entry->actor_person_id, $entry->actor_integration_key_id]);
    }

    public function test_a_holder_the_caller_may_not_see_is_refused_as_a_holding_that_does_not_exist_is(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchRecordHandedOverMethods, Permission::MoneyBillerSwitchSwitchBiller]);

        $hidden = $this->switchStorage($tote, $as)->assertStatus(403);
        $missing = $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.str_repeat('A', PublicId::LENGTH).'/switchBiller', ['billedBy' => 'here'], $as)->assertStatus(403);

        $this->assertSame($missing->json('error'), $hidden->json('error'));
        $this->assertSame(MembershipBiller::ImportSource, $this->rereadHolding($tote)->billed_by);
    }

    public function test_a_switch_asks_a_recent_reauthentication(): void
    {
        $today = $this->billingToday();
        $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $this->reauthentications->given = false;

        $this->switchStorage($tote, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(MembershipBiller::ImportSource, $this->rereadHolding($tote)->billed_by);
    }

    public function test_the_list_of_holdings_keeps_to_who_bills_them(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $term = $this->toteTerm();
        $stays = $this->broughtTote($payer, MembershipDetails::addDays($today, 4), $term);
        $switched = $this->broughtTote($payer, MembershipDetails::addDays($today, 4), $term);
        [, $as] = $this->signedIn(self::SWITCHES_STORAGE);
        $this->switchStorage($switched, $as)->assertStatus(200);
        [, $lists] = $this->signedIn([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $itemId = $this->stored(Item::class)->whereKey($term->item_id)->sole()->public_id;

        $store = $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$itemId.'&billedBy=importSource', headers: $lists)->assertStatus(200)->json('items.*.id');
        $here = $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$itemId.'&billedBy=here', headers: $lists)->assertStatus(200)->json('items.*.id');

        $this->assertSame([[$stays->public_id], [$switched->public_id]], [$store, $here]);
    }

    /**
     * How many entries the audit trail holds of a record.
     *
     * @param  string  $recordId  The record's public id.
     */
    private function entriesOf(string $recordId): int
    {
        return DB::table('audit_entries')->where('record_public_id', $recordId)->count();
    }
}
