<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PeriodSource;
use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginAdministration;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewPerson;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * The import engine against an import source of the test's own (MIG-2, MIG-3, MIG-6,
 * MIG-14, MIG-22, MIG-25): it makes, changes and leaves records as the links and the matching rules say,
 * a second identical run changes nothing, nothing is announced, a dry run writes nothing, what it cannot
 * destination is listed and nothing is guessed, a membership this system bills is left alone, and one run of a
 * source at a time.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ImportEngineTest extends ImportsTestCase
{
    public function test_a_run_makes_people_a_household_and_memberships_and_links_each(): void
    {
        $source = $this->source();
        $single = $this->memberships->plan();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['level-1' => $single, 'level-2' => $family]);
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('c1', 'Amber Sample', [ImportFields::EMAIL => "amber-{$tail}@example.org", ImportFields::PHONE => '+1 555 0100 0001', ImportFields::DATE_OF_BIRTH => $this->day(-12000)]),
            self::personRecord('c2', 'Birch Sample', [ImportFields::EMAIL => "birch-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'b7', ImportFields::HOUSEHOLD_PAYER => true]),
            self::personRecord('c3', 'Cedar Sample', [ImportFields::EMAIL => "cedar-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'b7']),
            self::membershipRecord('c1', 'c1', 'level-1', $this->day(-20), $this->day(10), 'good'),
            self::membershipRecord('c2', 'c2', 'level-2', $this->day(-40), $this->day(-5), 'grace'),
            self::membershipRecord('c3', 'c3', 'level-9', $this->day(-40), $this->day(-5)),
        );
        $records = $this->recordCounts();

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertFalse($run->dryRun);
        $this->assertSame([3, 1, 2], $this->madeSince($records), 'Three people, one household and two memberships are made.');
        $this->assertSame(0, $run->changedCount);
        $this->assertSame(1, $run->unplacedCount, 'The membership on a plan nobody mapped is not placed.');
        $this->assertSame(0, $run->refusedCount);
        $amber = $this->linked($source->recordId, ImportLinkType::Person, 'c1', Person::class);
        $this->assertSame('Amber Sample', $amber->display_name);
        $this->assertSame($this->day(-12000), $amber->date_of_birth);
        $this->assertSame("amber-{$tail}@example.org", $this->app->make(PersonRepository::class)->getEmail($amber)?->value);
        $this->assertSame('+1 555 0100 0001', $this->app->make(PersonRepository::class)->getPhone($amber)?->value);
        $birch = $this->linked($source->recordId, ImportLinkType::Person, 'c2', Person::class);
        $cedar = $this->linked($source->recordId, ImportLinkType::Person, 'c3', Person::class);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->findForPerson($birch);
        $this->assertNotNull($household);
        $this->assertSame($birch->id, $households->getPayer($household)->id);
        $this->assertSame($household->id, $households->findForPerson($cedar)?->id);
        $amberMembership = $this->linked($source->recordId, ImportLinkType::Membership, 'c1', Membership::class);
        $this->assertSame(MembershipBiller::ImportSource, $amberMembership->billed_by);
        $this->assertSame($single->id, $amberMembership->plan_id);
        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $amberMembership->id)->sole();
        $this->assertSame([$this->day(-20), $this->day(10), PeriodSource::Import], [$span->starts_on, $span->paid_through, $span->recorded_by]);
        $birchMembership = $this->linked($source->recordId, ImportLinkType::Membership, 'c2', Membership::class);
        $this->assertSame($household->id, $birchMembership->household_id, 'A family plan covers the household.');
        $this->assertEquals([new UnplacedEntry('memberships', 'c3', 'No plan here is mapped to its plan at the source, level-9.')], $this->notPlacedOf($run));
        $this->assertSame([
            ['people', 3, 3],
            ['people here that the source no longer gives', 0, 0],
            ['households', 1, 1],
            ['households here that the source no longer gives', 0, 0],
            ['memberships', 3, 2],
            ['memberships here that the source no longer gives', 0, 0],
        ], array_slice($this->comparison($run), 0, 6));
        $byPlan = array_slice($this->comparison($run), 6);
        $this->assertContains(["memberships on {$single->name}", 1, 1], $byPlan);
        $this->assertContains(["memberships on {$single->name} that are good", 1, 1], $byPlan);
        $this->assertContains(["memberships on {$family->name} that are grace", 1, 1], $byPlan);
    }

    public function test_a_second_identical_run_changes_nothing(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Dune Sample', [ImportFields::EMAIL => "dune-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'h1', ImportFields::HOUSEHOLD_PAYER => true]),
            self::membershipRecord('p1', 'p1', 'level-1', $this->day(-3), $this->day(27)),
        );
        $before = $this->recordCounts();
        $this->importFrom($source);
        $this->assertSame([1, 1, 1], $this->madeSince($before));
        $records = $this->recordCounts();
        $entries = $this->lastEntry();

        $second = $this->importFrom($source);

        $this->assertSame([0, 0, 3, 0, 0], [$second->madeCount, $second->changedCount, $second->unchangedCount, $second->unplacedCount, $second->refusedCount]);
        $this->assertSame($records, $this->recordCounts());
        $this->assertSame(0, $this->entriesAbout(['person', 'contactPoint', 'household', 'householdMember', 'membership', 'membershipPeriod', 'importLink'], $entries), 'Nothing but the run itself is written.');
    }

    public function test_a_change_at_the_source_is_brought_and_a_person_on_record_is_matched_by_email(): void
    {
        $first = $this->source();
        $source = $this->source();
        $email = 'marram-'.$this->tail().'@example.org';
        $this->held->hold($first->name(), self::personRecord('e1', 'Marram Sample', [ImportFields::EMAIL => $email, ImportFields::DATE_OF_BIRTH => $this->day(-11000)]));
        $this->importFrom($first);
        $onRecord = $this->linked($first->recordId, ImportLinkType::Person, 'e1', Person::class);
        $this->held->hold($source->name(), self::personRecord('m1', 'Marram Otherwise', [ImportFields::EMAIL => strtoupper($email), ImportFields::DATE_OF_BIRTH => $this->day(-9000)]));
        $people = $this->rows('people');

        $matched = $this->importFrom($source);

        $this->assertSame([0, 1], [$matched->madeCount, $matched->changedCount], 'Matched by an address an import wrote, whatever its case, its name and its day of birth (D189), linked, and its details brought as the source writes them.');
        $this->assertSame($people, $this->rows('people'));
        $this->assertSame($onRecord->id, $this->linked($source->recordId, ImportLinkType::Person, 'm1', Person::class)->id);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('m1', 'A New Name', [ImportFields::EMAIL => strtoupper($email)]));
        $renamed = $this->importFrom($source);

        $this->assertSame([0, 1, 0], [$renamed->madeCount, $renamed->changedCount, $renamed->unchangedCount]);
        $this->assertSame('A New Name', $this->stored(Person::class)->whereKey($onRecord->id)->sole()->display_name);
    }

    public function test_the_source_s_new_address_takes_the_messages_of_a_person_it_keeps_and_leaves_the_sign_in_address(): void
    {
        $source = $this->source();
        $email = 'sedge-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('s1', 'Sedge Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $sedge = $this->linked($source->recordId, ImportLinkType::Person, 's1', Person::class);
        $this->assertSame($email, $this->app->make(SignInAddressRepository::class)->findForPerson($sedge)?->value);
        $moved = 'sedge-moved-'.$this->tail().'@example.org';

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s1', 'Sedge Sample', [ImportFields::EMAIL => $moved]));
        $this->importFrom($source);

        $records = $this->app->make(PersonRepository::class);
        $this->assertSame($moved, $records->getMessageEmail($sedge)?->value);
        $this->assertNotNull($records->getMessageEmail($sedge)->confirmed_at, 'The source vouches for the address it gives.');
        $this->assertSame($moved, $records->getEmail($sedge)?->value, 'Its messages go to the address the source gives (MEM-21, MIG-25).');
        $this->assertSame($email, $this->app->make(SignInAddressRepository::class)->findForPerson($sedge)?->value, 'The import never moves a sign-in address.');
    }

    public function test_while_the_source_is_in_charge_an_admins_change_of_the_sign_in_address_leaves_the_messages_on_its_address(): void
    {
        $source = $this->source();
        $email = 'rush-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('r1', 'Rush Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $rush = $this->linked($source->recordId, ImportLinkType::Person, 'r1', Person::class);
        $this->assertTrue($this->app->make(ContactDetailsOwnership::class)->isManagedExternally($rush), 'The source is in charge of a person it brought who set no password here.');
        $signIns = $this->app->make(SignInAddressRepository::class);
        $this->assertFalse($signIns->isMessageEmailFollowing($rush));
        $new = 'rush-new-'.$this->tail().'@example.org';
        $admin = $this->app->make(PersonRepository::class)->create(new NewPerson('Sample Admin'));
        $check = $signIns->recordIdCheck($rush, 'Passport', ActedBy::person($admin), $new, false);
        $this->assertNotInstanceOf(Refusal::class, $check);

        $signIns->changeAddressForAnother($rush, $new, $check);

        $this->assertSame($new, $signIns->findForPerson($rush)?->value);
        $this->assertSame($email, $this->app->make(PersonRepository::class)->getEmail($rush)?->value, 'The messages stay on the address the source gives (MIG-25).');
    }

    public function test_the_source_s_one_name_is_the_legal_name_and_a_display_name_the_person_chose_stays(): void
    {
        $source = $this->source();
        $email = 'lark-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('n1', 'Lark Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $lark = $this->linked($source->recordId, ImportLinkType::Person, 'n1', Person::class);
        $this->assertSame(['Lark Sample', 'Lark Sample'], [$lark->legal_name, $lark->display_name], 'Made, both names are the source\'s one name.');
        $this->app->make(PersonRepository::class)->updateDetails($lark, new UpdateDetailsRequest(displayName: 'Larkspur'));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('n1', 'Lark Renamed', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);

        $stored = $this->stored(Person::class)->whereKey($lark->id)->sole();
        $this->assertSame(['Lark Renamed', 'Larkspur'], [$stored->legal_name, $stored->display_name], 'The import brings the legal name and leaves the display name the person chose.');
    }

    public function test_a_legal_name_an_id_check_accepted_is_left_and_the_difference_listed(): void
    {
        $source = $this->source();
        $email = 'wren-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('w1', 'Wren Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $wren = $this->linked($source->recordId, ImportLinkType::Person, 'w1', Person::class);
        $checker = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Checker'));
        $this->app->make(IdentityChecks::class)->record($wren, IdentityDocumentType::Passport, ActedBy::person($checker));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('w1', 'Wren Otherwise', [ImportFields::EMAIL => $email]));
        $run = $this->importFrom($source);

        $this->assertSame('Wren Sample', $this->stored(Person::class)->whereKey($wren->id)->sole()->legal_name, 'The import never changes a locked legal name.');
        $this->assertEquals([new UnplacedEntry('people', 'w1', 'Its name differs from the legal name an ID check accepted here, so the import leaves the legal name.')], $this->unplacedOf($run));
    }

    public function test_nothing_is_announced_by_an_import(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $this->held->hold($source->name(), self::personRecord('n2', 'First Name'));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('n1', 'Ember Sample', [ImportFields::EMAIL => 'ember-'.$this->tail().'@example.org']),
            self::personRecord('n2', 'Changed Name'),
            self::membershipRecord('n1', 'n1', 'level-1', $this->day(-1), $this->day(29)),
        );
        $outbox = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');
        $records = $this->recordCounts();

        $run = $this->importFrom($source);

        $this->assertSame([[1, 0, 1], 1], [$this->madeSince($records), $run->changedCount]);
        $this->assertSame($outbox, $this->rows('hook_outbox'), 'No hook is written for what an import brings.');
        $this->assertSame($jobs, $this->rows('jobs'), 'No job is pushed.');
    }

    public function test_nothing_is_announced_for_a_household_joined_or_left_a_payer_changed_or_a_span_corrected(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['fam' => $family]);
        $tail = $this->tail();
        $person = static fn (string $id, ?string $group, bool $pays): ImportedRecord => self::personRecord($id, "Sample {$id}", [ImportFields::EMAIL => "{$id}-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => $group, ImportFields::HOUSEHOLD_PAYER => $pays]);
        $this->held->hold($source->name(), $person('q1', 'b1', true), $person('q2', 'b1', false), $person('q3', null, false), self::membershipRecord('q1:fam', 'q1', 'fam', $this->day(-10), $this->day(40)), self::membershipRecord('q2:fam', 'q2', 'fam', $this->day(-10), $this->day(40)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $person('q1', 'b1', false), $person('q2', 'b1', true), $person('q3', 'b1', false), self::membershipRecord('q1:fam', 'q1', 'fam', $this->day(-10), $this->day(40)), self::membershipRecord('q2:fam', 'q2', 'fam', $this->day(-10), $this->day(20)));
        $outbox = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');
        $messages = $this->rows('messages');
        $corrections = $this->rows('membership_period_corrections');

        $run = $this->importFrom($source);

        $this->assertGreaterThan(0, $run->changedCount);
        $this->assertSame($corrections + 1, $this->rows('membership_period_corrections'), 'The shortened span is corrected.');
        $this->assertSame([$outbox, $jobs, $messages], [$this->rows('hook_outbox'), $this->rows('jobs'), $this->rows('messages')], 'Nothing is announced, queued or sent.');
    }

    public function test_a_dry_run_writes_nothing_and_reports_what_a_real_run_would_do(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $this->held->hold(
            $source->name(),
            self::personRecord('d1', 'Fern Sample', [ImportFields::EMAIL => 'fern-'.$this->tail().'@example.org']),
            self::personRecord('d2', ''),
            self::membershipRecord('d1', 'd1', 'level-1', $this->day(-1), $this->day(29), 'good'),
        );
        $records = $this->recordCounts();
        $entries = $this->lastEntry();

        $dry = $this->importFrom($source, true);

        $this->assertTrue($dry->dryRun);
        $this->assertSame(ImportRunState::Finished, $dry->state);
        $this->assertSame(1, $dry->unplacedCount, 'It counts what it could not destination.');
        $this->assertSame($records, $this->recordCounts(), 'Nothing is written.');
        $this->assertSame(0, $this->entriesAbout(['person', 'contactPoint', 'membership', 'membershipPeriod', 'importLink'], $entries));
        $this->assertContains(['memberships', 1, 1], $this->comparison($dry), 'The comparison is of what a real run would leave.');
        $this->assertContains(["memberships on {$plan->name} that are good", 1, 1], $this->comparison($dry));
        $this->assertEquals([new UnplacedEntry('people', 'd2', 'It has no name. Correct it at the source; the next run reads it again.')], $this->unplacedOf($dry));

        $real = $this->importFrom($source);
        $this->assertSame([1, 0, 1], $this->madeSince($records), 'The real run makes the person and the membership.');
        $this->assertSame([$dry->madeCount, $dry->unplacedCount], [$real->madeCount, $real->unplacedCount], 'A real run does what the dry run said, so the dry run counted what it would make.');
    }

    public function test_an_ambiguous_record_is_listed_as_unplaced_and_no_person_is_made(): void
    {
        $source = $this->source();
        $email = 'shared-'.$this->tail().'@example.org';
        $records = $this->app->make(PersonRepository::class);
        foreach ([1, 2] as $n) {
            $records->create(new NewPerson(legalName: "Shared Sample {$n}", email: $email));
        }
        $this->held->hold($source->name(), self::personRecord('a1', 'Shared Sample', [ImportFields::EMAIL => $email]));
        $people = $this->rows('people');

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->madeCount, $run->changedCount, $run->unplacedCount]);
        $this->assertSame($people, $this->rows('people'), 'Nobody is made and nobody is guessed.');
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'a1')->first());
        $this->assertEquals([new UnplacedEntry('people', 'a1', 'Its email address is held by 2 people here, so it is not known to be one person\'s.')], $this->unplacedOf($run));
    }

    public function test_a_membership_this_system_is_in_charge_of_is_left_alone(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $holder = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($holder)?->value;
        $ours = $this->memberships->inGoodStanding($plan, $holder);
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $ours->id)->count();
        $this->held->hold(
            $source->name(),
            self::personRecord('o1', $holder->display_name, [ImportFields::EMAIL => $email]),
            self::membershipRecord('o1', 'o1', 'level-1', $this->day(-400), $this->day(-300)),
        );
        $records = $this->recordCounts();

        $run = $this->importFrom($source);

        $this->assertSame([[0, 0, 0], 0, 2], [$this->madeSince($records), $run->changedCount, $run->refusedCount], 'The person is linked and keeps their details; the membership this system bills is refused.');
        $this->assertSame(MembershipBiller::Here, $this->stored(Membership::class)->whereKey($ours->id)->sole()->billed_by);
        $this->assertSame($spans, $this->stored(MembershipPeriod::class)->where('membership_id', $ours->id)->count(), 'No span is written to it.');
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $holder->id)->count(), 'No second membership is opened beside it.');
    }

    public function test_a_person_who_signs_in_here_keeps_their_own_details(): void
    {
        $source = $this->source();
        $person = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->held->hold($source->name(), self::personRecord('s1', 'Another Name', [ImportFields::EMAIL => $email]));

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->madeCount, $run->changedCount, $run->refusedCount]);
        $this->assertSame($person->display_name, $this->stored(Person::class)->whereKey($person->id)->sole()->display_name);
        $this->assertSame($person->id, $this->linked($source->recordId, ImportLinkType::Person, 's1', Person::class)->id, 'They are linked, so their memberships can be placed.');
    }

    public function test_the_source_is_in_charge_of_the_details_of_a_person_it_brought_until_they_sign_in_here(): void
    {
        $source = $this->source();
        $signsIn = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($signsIn)?->value;
        $neverImported = $this->people->person();
        $this->held->hold($source->name(), self::personRecord('c1', 'Linden Charge Sample'), self::personRecord('c2', 'Another Name', [ImportFields::EMAIL => $email]));

        $this->importFrom($source);

        $charge = $this->app->make(ContactDetailsOwnership::class);
        $this->assertTrue($charge->isManagedExternally($this->linked($source->recordId, ImportLinkType::Person, 'c1', Person::class)));
        $this->assertFalse($charge->isManagedExternally($signsIn), 'A person who signs in here is in charge of their own details.');
        $this->assertFalse($charge->isManagedExternally($neverImported));
        $linked = $this->linked($source->recordId, ImportLinkType::Person, 'c1', Person::class);
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($source, PluginState::Off)));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
        $this->assertFalse($charge->isManagedExternally($linked), 'A source that is off is in charge of nobody.');
    }

    public function test_two_runs_of_one_source_at_once_are_refused_and_a_run_is_worked_once(): void
    {
        $source = $this->source();
        $other = $this->source();
        $this->held->hold($source->name(), self::personRecord('t1', 'Grove Sample'));

        $waiting = $this->runs()->start($source, false, null, null);
        $second = $this->runs()->start($source, true, null, null);
        $now = $this->app->make(ImportEngine::class)->runNow($source, true, null, null);
        $elsewhere = $this->runs()->start($other, true, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $waiting);
        $this->assertSame(ImportRunState::Waiting, $waiting->state);
        $this->assertInstanceOf(Refusal::class, $second);
        $this->assertSame(RefusalCode::RunInProgress, $second->code);
        $this->assertInstanceOf(Refusal::class, $now);
        $this->assertSame(RefusalCode::RunInProgress, $now->code);
        $this->assertInstanceOf(ImportRunRecord::class, $elsewhere, 'A run of another source is not held up.');
        $engine = $this->app->make(ImportEngine::class);
        $this->assertSame(ImportRunState::Finished, $engine->run($waiting->publicId->value)?->state);
        $this->assertNull($engine->run($waiting->publicId->value), 'A run already worked is left as it is.');
        $this->assertSame(1, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count(), 'Its one person was placed once.');
        $this->assertInstanceOf(ImportRunRecord::class, $this->runs()->start($source, true, null, null), 'Once it has ended, another may start.');
    }

    public function test_the_database_holds_one_run_in_progress_for_each_source(): void
    {
        $source = $this->source();
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);

        try {
            DB::transaction(fn (): bool => $this->app->make(WorkingStore::class)->write(WorkingTable::ImportRuns, fn (Builder $runs): bool => $runs->insert([
                'public_id' => $this->ids->next()->value, 'plugin_id' => $source->recordId, 'person_id' => null, 'started_by_person' => null, 'dry_run' => true, 'type' => 'full',
                'state' => ImportRunState::Running->value, 'made_count' => 0, 'changed_count' => 0, 'unchanged_count' => 0, 'unplaced_count' => 0,
                'refused_count' => 0, 'possible_duplicate_count' => 0, 'failure' => null, 'started_at' => null, 'finished_at' => null,
                'created_at' => now()->utc()->format('Y-m-d H:i:s.uP'), 'updated_at' => now()->utc()->format('Y-m-d H:i:s.uP'),
            ])));
            $this->fail('A second run in progress of one source was written.');
        } catch (QueryException $refused) {
            $this->assertSame('23505', $refused->getCode());
            $this->assertStringContainsString('import_runs_one_in_progress', $refused->getMessage());
        }
    }

    #[Group('slow')]
    public function test_a_start_that_cannot_have_the_start_lock_is_refused(): void
    {
        $source = $this->source();
        $other = $this->otherConnection();
        $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([ImportRuns::START_LOCK.$source->recordId]);
        $runs = $this->rows('import_runs');

        try {
            $refused = $this->runs()->start($source, true, null, null);
        } finally {
            $other->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([ImportRuns::START_LOCK.$source->recordId]);
        }

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::RunInProgress, $refused->code);
        $this->assertSame($runs, $this->rows('import_runs'), 'No run is written beside the start that holds the lock.');
    }

    public function test_a_run_left_running_by_a_worker_that_stopped_is_failed_at_the_next_start(): void
    {
        $source = $this->source();
        $stuck = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $stuck);
        $this->assertNotNull($this->runs()->markRunning($stuck));

        $next = $this->runs()->start($source, true, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $next);
        $failed = $this->reread($stuck);
        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame(ImportRuns::STOPPED, $failed->failure);
    }

    public function test_a_run_a_live_worker_holds_survives_another_start(): void
    {
        $source = $this->source();
        $working = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $working);
        $this->assertNotNull($this->runs()->markRunning($working));
        $worker = $this->otherConnection();
        $worker->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([ImportRuns::RUN_LOCK.$source->recordId]);

        try {
            $next = $this->runs()->start($source, true, null, null);
            $mirror = $this->app->make(ImportEngine::class)->runNow($source, true, null, null);
        } finally {
            $worker->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([ImportRuns::RUN_LOCK.$source->recordId]);
        }

        $this->assertInstanceOf(Refusal::class, $next);
        $this->assertSame(RefusalCode::RunInProgress, $next->code);
        $this->assertInstanceOf(Refusal::class, $mirror);
        $this->assertSame(RefusalCode::RunInProgress, $mirror->code);
        $this->assertSame(ImportRunState::Running, $this->reread($working)->state, 'The run its worker holds is left running.');
    }

    public function test_a_waiting_run_nobody_takes_within_its_time_limit_is_failed_at_the_next_start(): void
    {
        $source = $this->source();
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);
        $this->assertInstanceOf(Refusal::class, $this->runs()->start($source, true, null, null), 'Within its time limit it still waits for a worker.');

        $this->travel(ImportSettings::DEFAULT_RUN_SECONDS + 1)->seconds();
        $next = $this->runs()->start($source, true, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $next);
        $failed = $this->reread($waiting);
        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame(ImportRuns::NEVER_WORKED, $failed->failure);
        $this->assertNull($this->app->make(ImportEngine::class)->run($waiting->publicId->value), 'Its job, if it comes, leaves it.');
    }

    public function test_a_run_started_to_be_worked_at_once_is_written_as_running_and_never_waits(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('k1', 'Kestrel Sample'));
        $jobs = $this->rows('jobs');

        $run = $this->importFrom($source, true);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertNotNull($run->startedAt);
        $this->assertSame($jobs, $this->rows('jobs'), 'Nothing is pushed for a run its starter works.');
    }

    public function test_a_source_that_refuses_fails_a_dry_run_and_a_real_run_alike_and_writes_nothing(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('r1', 'Hazel Sample'));
        $this->held->refuse($source->name(), new Refusal(RefusalCode::Unavailable, 'The field map is not set, so nothing is read.', 'Not set.'));
        $people = $this->rows('people');

        foreach ([true, false] as $dryRun) {
            $run = $this->importFrom($source, $dryRun);

            $this->assertSame(ImportRunState::Failed, $run->state);
            $this->assertSame('The source refused a read: The field map is not set, so nothing is read.', $run->failure);
            $this->assertNotNull($run->finishedAt);
        }
        $this->assertSame($people, $this->rows('people'));
    }

    public function test_a_refresh_brings_one_person_up_to_date_and_nobody_else(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $this->held->hold($source->name(), self::personRecord('f1', 'Iris Sample'), self::personRecord('f2', 'Jade Sample'));
        $this->importFrom($source);
        $iris = $this->linked($source->recordId, ImportLinkType::Person, 'f1', Person::class);
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('f1', 'Iris Renamed'),
            self::personRecord('f2', 'Jade Renamed'),
            self::membershipRecord('f1', 'f1', 'level-1', $this->day(-2), $this->day(28)),
            self::membershipRecord('f2', 'f2', 'level-1', $this->day(-2), $this->day(28)),
        );
        $records = $this->recordCounts();

        $refresh = $this->importFrom($source, false, $iris);

        $this->assertSame($iris->id, $refresh->personId);
        $this->assertSame([[0, 0, 1], 1], [$this->madeSince($records), $refresh->changedCount], 'The name is changed and her membership made.');
        $this->assertSame('Iris Renamed', $this->stored(Person::class)->whereKey($iris->id)->sole()->display_name);
        $this->assertSame('Jade Sample', $this->linked($source->recordId, ImportLinkType::Person, 'f2', Person::class)->display_name);
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', 'membership')->where('source_reference', 'f2')->first());
        $this->assertSame([['people', 1, 1], ['households', 0, 0], ['memberships', 1, 1]], array_slice($this->comparison($refresh), 0, 3));
    }

    /**
     * The local record a source's record is linked to.
     *
     * @template TModel of Model
     *
     * @param  ?int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id.
     * @param  class-string<TModel>  $model  The local record's model.
     * @return TModel
     */
    private function linked(?int $pluginId, ImportLinkType $type, string $externalId, string $model): object
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $pluginId)->where('type', $type->value)->where('source_reference', $externalId)->sole();

        return (new $model)->newQuery()->whereKey($link->localId())->sole();
    }

    /**
     * How many rows each table an import writes holds.
     *
     * @return array<string, int>
     */
    private function recordCounts(): array
    {
        $counts = [];
        foreach (['people', 'contact_points', 'households', 'household_members', 'memberships', 'membership_periods', 'import_links'] as $table) {
            $counts[$table] = $this->rows($table);
        }

        return $counts;
    }

    /**
     * How many people, households and memberships were made since some counts were taken. A run's tally
     * of what it made also counts each certification entering requires that it grants a member it brings
     * (MIG-24), and which those are is what other tests left at the top, so what a run made of the test's
     * own is read from the rows it wrote.
     *
     * @param  array<string, int>  $before  The counts, as {@see recordCounts()} took them.
     * @return list<int> The people, the households and the memberships made, in that order.
     */
    private function madeSince(array $before): array
    {
        $now = $this->recordCounts();

        return [$now['people'] - $before['people'], $now['households'] - $before['households'], $now['memberships'] - $before['memberships']];
    }

    /**
     * The key of the newest audit entry, or 0 for none.
     */
    private function lastEntry(): int
    {
        return (int) DB::table('audit_entries')->max('id');
    }

    /**
     * How many audit entries about some types of record were written after one.
     *
     * @param  list<string>  $types  The types, as the trail names them.
     * @param  int  $after  The key of the entry they come after.
     */
    private function entriesAbout(array $types, int $after): int
    {
        return DB::table('audit_entries')->where('id', '>', $after)->whereIn('record_type', $types)->count();
    }
}
