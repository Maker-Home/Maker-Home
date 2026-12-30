<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\PeopleImport;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipStatusService;
use App\Support\Api\Caller;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\MembershipDetails;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/** A household's one membership as the import follows the source's groups (MIG-2, R207, MIG-3, MIG-25, MEM-17). */
final class ImportHouseholdMembershipsTest extends ImportsTestCase
{
    /** The line of a membership ended because its holder moved to another plan at the source, which names no day of it. */
    private const string MOVED = 'This membership\'s holder moved to another plan at the source, so it was ended here.';

    private HouseholdRepository $households;

    private MembershipStatusService $statuses;

    private Plan $family;

    private string $mail;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->households = $this->app->make(HouseholdRepository::class);
        $this->statuses = $this->app->make(MembershipStatusService::class);
        $this->family = $this->memberships->plan(4);
        $this->mail = $this->tail();
    }

    public function test_a_member_who_leaves_to_coordinate_another_group_stands_through_the_new_households_one_membership(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $first = $this->membershipOf($source, 'p1:fam');

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b2', true], 'p3' => ['b2', false]], ['p1', 'p2', 'p3']);
        $run = $this->importFrom($source);

        $second = $this->households->findForPerson($this->person($source, 'p2'));
        $this->assertNotNull($second);
        $this->assertNotSame($first->household_id, $second->id);
        $covering = $this->stored(Membership::class)->where('household_id', $second->id)->get();
        $this->assertCount(1, $covering, 'The new household has its one membership.');
        $this->assertSame($covering->sole()->id, $this->membershipOf($source, 'p2:fam')->id, 'The mover\'s record is linked to it now.');
        $this->assertSame($covering->sole()->id, $this->membershipOf($source, 'p3:fam')->id);
        $this->assertSame(MembershipStatus::Good, $this->getStatusTomorrow($source, 'p2'));
        $this->assertSame(MembershipStatus::Good, $this->getStatusTomorrow($source, 'p3'));
        $this->assertSame(MembershipStatus::Good, $this->getStatusTomorrow($source, 'p1'));
        $this->assertSame($first->id, $this->membershipOf($source, 'p1:fam')->id, 'The first household keeps its own.');
        $this->assertSame([], $this->notPlacedOf($run));
    }

    public function test_a_coordinator_replaced_who_leaves_stands_through_it_no_more_and_the_membership_stays_with_the_household(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');

        $this->hold($source, ['p1' => [null, false], 'p2' => ['b1', true]], ['p2']);
        $this->importFrom($source);

        $this->assertNull($this->households->findForPerson($this->person($source, 'p1')));
        $this->assertTrue($this->statuses->getStatusOnDate($this->person($source, 'p1'), $this->day(1))->isNone(), 'The one who left has no standing through it.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusTomorrow($source, 'p2'));
        $this->assertSame($shared->id, $this->statuses->getStatusOnDate($this->person($source, 'p2'), $this->day(1))->membership?->id, 'The membership stays with the household and its new payer.');
        $stored = $this->stored(Membership::class)->whereKey($shared->id)->sole();
        $this->assertSame($this->person($source, 'p1')->id, $stored->person_id, 'Nothing is re-homed: the row is as it was written.');
    }

    public function test_a_coordinator_who_leaves_stands_through_it_to_their_last_day_in_every_answer_and_reads_it_no_more(): void
    {
        $zone = new \DateTimeZone('Pacific/Auckland');
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, $zone->getName());
        $today = $this->app->make(MembershipDays::class)->today();
        $this->travelTo(new \DateTimeImmutable("{$today} 23:30", $zone));
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');
        $this->hold($source, ['p1' => [null, false], 'p2' => ['b1', true]], ['p2']);
        $this->importFrom($source);
        $leaver = $this->person($source, 'p1');
        $payer = $this->person($source, 'p2');
        $tomorrow = MembershipDetails::addDays($today, 1);

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusOnDate($leaver, $today)->status, 'Their last day is a day of the household.');
        $this->assertTrue($this->statuses->getStatusOnDate($leaver, $tomorrow)->isNone(), 'The day after it, nothing covers them.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusOnDate($leaver, MembershipDetails::addDays($today, -10))->status, 'A past day is read as it was.');
        $this->assertSame([$leaver->id => MembershipStatus::Good, $payer->id => MembershipStatus::Good], $this->statuses->getStatusesNow([$leaver, $payer]), 'A list half an hour before midnight reads their last day.');

        $this->app->forgetInstance(Authorizer::class);
        $asLeaver = $this->as($leaver);
        $asPayer = $this->as($payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$shared->public_id, headers: $asPayer)->assertStatus(200)
            ->assertJsonPath('id', $shared->public_id)->assertJsonPath('person.id', $payer->public_id)->assertJsonPath('status', MembershipStatus::Good->value);
        $this->callOperation('GET', '/api/v1/memberships/'.$shared->public_id, headers: $asLeaver)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/memberships', headers: $asPayer)->assertStatus(200)->assertJsonPath('items.0.id', $shared->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$leaver->public_id.'/memberships', headers: $asLeaver)->assertStatus(200)->assertJsonCount(0, 'items');

        $this->travelTo(new \DateTimeImmutable("{$tomorrow} 00:30", $zone));
        $this->assertSame([$leaver->id => null, $payer->id => MembershipStatus::Good], $this->statuses->getStatusesNow([$leaver, $payer]), 'Half an hour after midnight they stand as no member in every list.');
        $this->assertTrue($this->statuses->getStatusNow($leaver)->isNone());
    }

    public function test_a_family_record_whose_group_is_not_placed_opens_no_membership_of_its_own(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', true]], ['p1', 'p2']);
        $memberships = $this->rows('memberships');

        $run = $this->importFrom($source);

        $this->assertSame($memberships, $this->rows('memberships'), 'Nothing is opened until the household exists.');
        $reasons = array_map(static fn (object $entry): string => $entry->reason, $this->notPlacedOf($run));
        $this->assertContains('This membership\'s household at the source, b1, is not placed here, so no membership is opened for it until it is.', $reasons);
        $this->assertCount(2, array_filter($reasons, static fn (string $reason): bool => str_starts_with($reason, 'This membership\'s household at the source')));
    }

    public function test_a_new_coordinator_with_no_linked_record_is_linked_to_the_households_one_membership(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');

        $this->hold($source, ['p3' => ['b1', true], 'p1' => ['b1', false], 'p2' => ['b1', false]], ['p3', 'p1', 'p2'], $this->day(60));
        $this->importFrom($source);

        $this->assertCount(1, $this->stored(Membership::class)->where('household_id', $shared->household_id)->get(), 'No second membership is made for the household.');
        $this->assertSame($shared->id, $this->membershipOf($source, 'p3:fam')->id);
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($source, 'p2', $this->day(45)), 'The new coordinator\'s record writes its days.');
    }

    public function test_a_household_this_system_bills_is_left_as_it_is_and_listed_refused(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($shared, MembershipBiller::Here)));

        $this->hold($source, ['p1' => ['b1', true], 'p2' => [null, false]], ['p1']);
        $run = $this->importFrom($source);

        $this->assertSame($shared->household_id, $this->households->findForPerson($this->person($source, 'p2'))?->id, 'The member stays: this system is in charge of the household now.');
        $this->assertContains([ImportTally::HOUSEHOLD_TYPE, 'b1', 'This household is covered by a membership billed here, so the import changes nothing of it.', null], $this->differencesOf($run));
        $this->assertGreaterThanOrEqual(1, $run->refusedCount);
    }

    public function test_a_record_that_does_not_carry_the_group_field_leaves_its_person_where_they_are(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]]);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p2'));
        $this->assertNotNull($household);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Sample p1', [ImportFields::EMAIL => "p1-{$this->mail}@example.org"]), self::personRecord('p2', 'Sample p2', [ImportFields::EMAIL => "p2-{$this->mail}@example.org"]));

        $this->importFrom($source);

        $this->assertSame($household->id, $this->households->findForPerson($this->person($source, 'p2'))?->id);
        $this->assertSame($household->id, $this->households->findForPerson($this->person($source, 'p1'))?->id);
    }

    public function test_a_run_on_a_schedule_changes_no_household_when_the_source_names_none_for_anybody(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]]);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p2'));
        $this->hold($source, ['p1' => [null, false], 'p2' => [null, false]]);

        $scheduled = $this->app->make(ImportEngine::class)->runNow($source, false, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $scheduled);
        $this->assertSame($household?->id, $this->households->findForPerson($this->person($source, 'p2'))?->id, 'Nothing is changed by a run nobody started.');
        $this->assertSame([ImportTally::HOUSEHOLD_TYPE, '', 'The source names no household for anybody, though it gave households before, so a run on a schedule changes no household.', null], $this->differencesOf($scheduled)[0]);
        $this->importFrom($source);
        $this->assertNull($this->households->findForPerson($this->person($source, 'p2')), 'A run started by hand follows the source.');
    }

    public function test_a_place_in_a_household_the_import_makes_starts_on_the_households_first_day_unless_the_source_gives_one(): void
    {
        $source = $this->source();
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            $this->personOf('p1', 'b1', true),
            $this->personOf('p2', 'b1', false),
            $this->personOf('p3', 'b1', false, [ImportFields::HOUSEHOLD_SINCE => $this->day(-50)]),
            self::membershipRecord('p1:fam', 'p1', 'fam', $this->day(-100), $this->day(30)),
        );
        $this->mapPlans($source, ['fam' => $this->family]);

        $this->importFrom($source);

        $household = $this->households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($household);
        $this->assertSame($this->day(-100), $this->placeOf($source, 'p1')->first_day);
        $this->assertSame($this->day(-100), $this->placeOf($source, 'p2')->first_day, 'A spouse or child stands from the household membership\'s first day.');
        $this->assertSame($this->day(-50), $this->placeOf($source, 'p3')->first_day, 'Unless the source gives a day for that person.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($source, 'p2', $this->day(-80)));
        $this->assertTrue($this->statuses->getStatusOnDate($this->person($source, 'p3'), $this->day(-80))->isNone());
    }

    public function test_a_change_of_level_at_the_source_opens_the_new_membership_and_ends_the_old_one(): void
    {
        $source = $this->source();
        $single = $this->memberships->plan();
        $other = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $single, 'two' => $other]);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), self::membershipRecord('p1:one', 'p1', 'one', $this->day(-60), $this->day(30)));
        $this->importFrom($source);
        $old = $this->membershipOf($source, 'p1:one');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), self::membershipRecord('p1:two', 'p1', 'two', $this->day(-5), $this->day(60)));
        $run = $this->importFrom($source);

        $new = $this->membershipOf($source, 'p1:two');
        $this->assertSame($other->id, $new->plan_id, 'The mirror follows the change of plan.');
        $this->assertSame([$this->day(-6)], $this->endsOf($old), 'The old one ends the day before the new one begins.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($source, 'p1', $this->day(10)));
        $this->assertSame($new->id, $this->statuses->getStatusOnDate($this->person($source, 'p1'), $this->day(10))->membership?->id);
        $this->assertContains([ImportType::Memberships->value, 'p1:one', self::MOVED, $this->person($source, 'p1')->id], $this->differencesOf($run));
        $this->assertNotContains('p1:one', array_map(static fn (array $line): string => $line[2] === 'The source no longer gives this membership, so it was ended here.' ? $line[1] : '', $this->differencesOf($run)), 'It is listed once, as ended for the move, and not ended again as gone.');
        $this->assertSame(ImportLinkEnd::MovedPlan, $this->link($source, ImportLinkType::Membership, 'p1:one')->end_type, 'Its record\'s link ends with it.');
        $this->assertASecondRunCountsListsAndWritesNothingOf($source, 'p1:one');
    }

    public function test_a_change_of_level_that_keeps_the_first_day_ends_the_old_membership_yesterday_and_says_so(): void
    {
        $source = $this->source();
        $single = $this->memberships->plan();
        $other = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $single, 'two' => $other]);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), self::membershipRecord('p1:one', 'p1', 'one', $this->day(-60), $this->day(30)));
        $this->importFrom($source);
        $old = $this->membershipOf($source, 'p1:one');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), self::membershipRecord('p1:two', 'p1', 'two', $this->day(-60), $this->day(60)));
        $run = $this->importFrom($source);

        $this->assertSame([$this->day(-1)], $this->endsOf($old), 'A member-since day kept across the change says nothing of when it was made: the old one ends the day before the run.');
        $this->assertContains([ImportType::Memberships->value, 'p1:one', self::MOVED, $this->person($source, 'p1')->id], $this->differencesOf($run));
        $this->assertASecondRunCountsListsAndWritesNothingOf($source, 'p1:one');
    }

    public function test_a_member_who_joins_another_persons_group_has_their_own_old_membership_ended(): void
    {
        $source = $this->source();
        $single = $this->memberships->plan();
        $this->mapPlans($source, ['fam' => $this->family, 'one' => $single]);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', 'b1', true), $this->personOf('p2', null, false),
            self::membershipRecord('p1:fam', 'p1', 'fam', $this->day(-30), $this->day(30)), self::membershipRecord('p2:one', 'p2', 'one', $this->day(-60), $this->day(30)));
        $this->importFrom($source);
        $own = $this->membershipOf($source, 'p2:one');

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);

        $this->assertSame([$this->day(-31)], $this->endsOf($own), 'Their own ends the day before the household\'s record of theirs begins.');
        $this->assertSame($this->membershipOf($source, 'p1:fam')->id, $this->statuses->getStatusOnDate($this->person($source, 'p2'), $this->day(10))->membership?->id);
    }

    public function test_a_person_moving_to_a_group_that_cannot_be_placed_stays_in_their_household(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p2'));

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b2', false], 'p3' => ['b2', false]], ['p1', 'p2', 'p3']);
        $run = $this->importFrom($source);

        $this->assertSame($household?->id, $this->households->findForPerson($this->person($source, 'p2'))?->id, 'Nothing is guessed: they stay where they are.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusTomorrow($source, 'p2'));
        $this->assertContains([ImportTally::HOUSEHOLD_TYPE, 'b2', 'The source puts this person in this household, which cannot be placed, so they stay in their household here until it can.', $this->person($source, 'p2')->id], $this->differencesOf($run));
    }

    public function test_a_member_who_leaves_has_their_link_ended_and_the_households_membership_is_not_gone(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => ['b1', false]], ['p1', 'p2', 'p3']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => [null, false]], ['p1', 'p2']);
        $gone = $this->importFrom($source);
        $ended = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', 'p3:fam')->sole();
        $this->assertNotNull($ended->ended_at, 'The leaver\'s link ends in the run they leave, though their record of it did not come in that run.');
        $this->assertSame([ImportLinkEnd::LeftHousehold, $shared->id], [$ended->end_type, $ended->membership_id]);
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => [null, false]], ['p1', 'p2', 'p3']);
        $this->importFrom($source);

        $this->assertNotContains(['memberships here that the source no longer gives', 0, 1], $this->comparison($gone), 'Another member\'s record still leads to the household\'s membership.');
        $this->assertContains(['memberships here that the source no longer gives', 0, 0], $this->comparison($gone));
        $this->assertSame([], array_values(array_filter($this->differencesOf($gone), static fn (array $line): bool => $line[0] === ImportType::Memberships->value)), 'Nothing of the household\'s membership is listed under anyone\'s name.');
        $this->assertNotSame($shared->id, $this->membershipOf($source, 'p3:fam')->id, 'The leaver\'s record leads to the household\'s membership no more.');
        $this->assertNull($this->statuses->getStatusOnDate($this->person($source, 'p3'), $this->day(1))->membership?->household_id);
    }

    public function test_a_membership_this_system_bills_whose_record_is_gone_is_left_and_listed(): void
    {
        $source = $this->source();
        $single = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $single]);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), $this->personOf('p2', null, false),
            self::membershipRecord('p1:one', 'p1', 'one', $this->day(-30), $this->day(30)), self::membershipRecord('p2:one', 'p2', 'one', $this->day(-30), $this->day(30)));
        $this->importFrom($source);
        $billed = $this->membershipOf($source, 'p1:one');
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($billed, MembershipBiller::Here)));
        $ends = $this->endsOf($billed);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->personOf('p1', null, false), $this->personOf('p2', null, false), self::membershipRecord('p2:one', 'p2', 'one', $this->day(-30), $this->day(30)));

        $run = $this->importFrom($source);

        $this->assertSame($ends, $this->endsOf($billed), 'This system bills it, so it is not ended.');
        $this->assertNull($this->link($source, ImportLinkType::Membership, 'p1:one')->ended_at);
        $this->assertSame(0, $run->changedCount, 'It is counted unchanged.');
        $this->assertContains([ImportType::Memberships->value, 'p1:one', 'The source no longer gives this membership, but it is billed here, so the import leaves it.', $this->person($source, 'p1')->id], $this->differencesOf($run));
    }

    public function test_a_household_gone_whole_has_everyone_leave_it_its_payers_place_closed_and_its_membership_ended(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p9' => ['b9', true]], ['p1', 'p2', 'p9']);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p2'));
        $this->assertNotNull($household);
        $shared = $this->membershipOf($source, 'p1:fam');
        $payer = $this->person($source, 'p1');
        $member = $this->person($source, 'p2');

        $this->hold($source, ['p9' => ['b9', true]], ['p9']);
        $run = $this->importFrom($source);

        $places = $this->stored(HouseholdMember::class)->where('household_id', $household->id)->get()->keyBy('person_id');
        $this->assertSame([$this->day(0), $this->day(0)], [$places->get($member->id)?->last_day, $places->get($payer->id)?->last_day], 'Each place ends today, the payer\'s closing it.');
        $this->assertSame([], $this->households->getPeople($household));
        $this->assertSame(ImportLinkEnd::LeftHousehold, $this->link($source, ImportLinkType::Membership, 'p2:fam')->end_type);
        $this->assertSame(ImportLinkEnd::Gone, $this->link($source, ImportLinkType::Household, 'b1')->end_type);
        $this->assertContains([ImportTally::HOUSEHOLD_TYPE, 'b1', 'The source no longer gives this household, so everyone left it and it was closed here.', $payer->id], $this->differencesOf($run));
        $this->assertSame([$this->day(-1)], $this->endsOf($shared), 'No record leads to its membership, so it is ended.');
    }

    public function test_a_household_gone_that_a_membership_this_system_bills_covers_is_left_and_listed(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p9' => ['b9', true]], ['p1', 'p9']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($shared, MembershipBiller::Here)));
        $payer = $this->person($source, 'p1');

        $this->hold($source, ['p9' => ['b9', true]], ['p9']);
        $run = $this->importFrom($source);

        $this->assertSame($shared->household_id, $this->households->findForPerson($payer)?->id, 'The household stays as it is.');
        $this->assertNull($this->link($source, ImportLinkType::Household, 'b1')->ended_at);
        $this->assertContains([ImportTally::HOUSEHOLD_TYPE, 'b1', 'The source no longer gives this household, but a membership billed here covers it, so the import leaves it.', $payer->id], $this->differencesOf($run));
    }

    public function test_a_non_payer_whose_record_is_gone_leaves_the_household_the_source_brought(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => ['b1', false]], ['p1', 'p2', 'p3']);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p3'));
        $this->assertNotNull($household);
        $leaver = $this->person($source, 'p3');

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);

        $this->assertNull($this->households->findForPerson($leaver), 'They leave the household.');
        $this->assertSame($this->day(0), $this->stored(HouseholdMember::class)->where('household_id', $household->id)->where('person_id', $leaver->id)->sole()->last_day);
        $this->assertSame(ImportLinkEnd::LeftHousehold, $this->link($source, ImportLinkType::Membership, 'p3:fam')->end_type);
        $this->assertSame(ImportLinkEnd::Gone, $this->link($source, ImportLinkType::Person, 'p3')->end_type, 'The person stays, with their link ended.');
        $this->assertSame($household->id, $this->households->findForPerson($this->person($source, 'p2'))?->id, 'The others stay.');
    }

    public function test_a_non_payer_whose_record_is_gone_stays_in_a_household_a_membership_this_system_bills_covers(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => ['b1', false]], ['p1', 'p2', 'p3']);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1:fam');
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($shared, MembershipBiller::Here)));
        $stayer = $this->person($source, 'p3');

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $run = $this->importFrom($source);

        $this->assertSame($shared->household_id, $this->households->findForPerson($stayer)?->id, 'The household is this system\'s record, so they keep their place.');
        $this->assertSame(ImportLinkEnd::Gone, $this->link($source, ImportLinkType::Person, 'p3')->end_type);
        $this->assertContains([ImportType::People->value, 'p3', PeopleImport::GONE_COVERED, $stayer->id], $this->differencesOf($run));
    }

    public function test_a_second_identical_run_and_a_dry_run_of_a_moved_group_write_nothing(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], ['p1', 'p2']);
        $this->importFrom($source);
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b2', true], 'p3' => ['b2', false]], ['p1', 'p2', 'p3']);
        $counts = $this->counts();
        $last = (int) DB::table('audit_entries')->max('id');

        $dry = $this->importFrom($source, true);

        $this->assertSame($counts, $this->counts(), 'A dry run writes nothing.');
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count());
        $real = $this->importFrom($source);
        $after = $this->counts();
        $last = (int) DB::table('audit_entries')->max('id');

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 0], [$again->madeCount, $again->changedCount, $again->refusedCount]);
        $this->assertSame($after, $this->counts());
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Nothing but the run itself is written.');
        $this->assertSame([$real->madeCount, $real->changedCount, $real->unplacedCount], [$dry->madeCount, $dry->changedCount, $dry->unplacedCount], 'The dry run said what the real run did.');
        $this->assertGreaterThan(0, $real->madeCount);
    }

    /**
     * Run again what the source holds, and hold the old record of a change of level to having been ended for good:
     * the run counts it nowhere, lists nothing of it, and writes nothing.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $reference  The source's id for the old record.
     */
    private function assertASecondRunCountsListsAndWritesNothingOf(InstalledPlugin $source, string $reference): void
    {
        $counts = $this->counts();
        $last = (int) DB::table('audit_entries')->max('id');

        $again = $this->importFrom($source);

        $this->assertContains(['memberships here that the source no longer gives', 0, 0], $this->comparison($again), 'The old record is not counted as gone.');
        $this->assertSame([], array_values(array_filter($this->unplacedOf($again), static fn (UnplacedEntry $line): bool => $line->sourceReference === $reference)), 'Nor listed.');
        $this->assertSame([0, 0, 0], [$again->madeCount, $again->changedCount, $again->refusedCount]);
        $this->assertSame($counts, $this->counts());
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Nothing but the run itself is written.');
    }

    /**
     * Hold the source's people, each in the group named or none, with a family membership record for
     * each person named, paid a month on, in place of what it held before.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  array<string, array{0: ?string, 1: bool}>  $people  Each person's group and whether they pay for it, by the source's id.
     * @param  list<string>  $members  The people who hold a membership record on the family level.
     * @param  ?string  $paidThrough  The last paid day of each record; a month on when null.
     */
    private function hold(InstalledPlugin $source, array $people, array $members = [], ?string $paidThrough = null): void
    {
        $this->mapPlans($source, ['fam' => $this->family]);
        $this->held->clear($source->name());
        $records = [];
        foreach ($people as $id => [$group, $pays]) {
            $records[] = $this->personOf($id, $group, $pays);
        }
        foreach ($members as $id) {
            $records[] = self::membershipRecord("{$id}:fam", $id, 'fam', $this->day(-30), $paidThrough ?? $this->day(30));
        }
        $this->held->hold($source->name(), ...$records);
    }

    /**
     * A person's record in a group or none.
     *
     * @param  string  $id  The source's id.
     * @param  ?string  $group  The group; null for none.
     * @param  bool  $pays  Whether they pay for it.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private function personOf(string $id, ?string $group, bool $pays, array $more = []): ImportedRecord
    {
        return self::personRecord($id, "Sample {$id}", [
            ImportFields::EMAIL => "{$id}-{$this->mail}@example.org",
            ImportFields::HOUSEHOLD_REFERENCE => $group,
            ImportFields::HOUSEHOLD_PAYER => $pays,
            ...$more,
        ]);
    }

    /**
     * The headers of a person calling with a token that reaches everything.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function as(Person $person): array
    {
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::Token, $person->publicId(), $this->ids->next(), [TokenScope::Everything]));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The person a source's record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->link($source, ImportLinkType::Person, $externalId)->localId())->sole();
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function membershipOf(InstalledPlugin $source, string $externalId): Membership
    {
        return $this->stored(Membership::class)->whereKey($this->link($source, ImportLinkType::Membership, $externalId)->localId())->sole();
    }

    /**
     * A source's link of a type.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id.
     */
    private function link(InstalledPlugin $source, ImportLinkType $type, string $externalId): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', $type->value)->where('source_reference', $externalId)->sole();
    }

    /**
     * The open place of a source's person.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person.
     */
    private function placeOf(InstalledPlugin $source, string $externalId): HouseholdMember
    {
        return $this->stored(HouseholdMember::class)->where('person_id', $this->person($source, $externalId)->id)->whereNull('last_day')->sole();
    }

    /**
     * A source's person's standing tomorrow.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person.
     */
    private function getStatusTomorrow(InstalledPlugin $source, string $externalId): ?MembershipStatus
    {
        return $this->getStatusOn($source, $externalId, $this->day(1));
    }

    /**
     * A source's person's standing on a day.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person.
     * @param  string  $day  The day.
     */
    private function getStatusOn(InstalledPlugin $source, string $externalId, string $day): ?MembershipStatus
    {
        return $this->statuses->getStatusOnDate($this->person($source, $externalId), $day)->status;
    }

    /**
     * The days each span of a membership ends on as read now.
     *
     * @param  Membership  $membership  The membership.
     * @return list<?string>
     */
    private function endsOf(Membership $membership): array
    {
        $memberships = $this->app->make(MembershipRepository::class);

        return array_values(array_map(static fn (MembershipPeriod $period): ?string => $memberships->getPaidThrough($period), $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all()));
    }

    /**
     * How many rows each table the import writes holds.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (['people', 'households', 'household_members', 'memberships', 'membership_periods', 'membership_period_corrections', 'import_links'] as $table) {
            $counts[$table] = $this->rows($table);
        }

        return $counts;
    }
}
