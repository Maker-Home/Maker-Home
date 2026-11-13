<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportRunState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PeriodSource;
use App\Models\Imports\ImportComparisonRow;
use App\Models\Imports\ImportLink;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportUnplacedRecord;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Support\Imports\ImportFields;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The import engine against an import source of the test's own (docs/design.md MIG-2, MIG-3, MIG-6,
 * MIG-14, MIG-22, MIG-25): it makes, changes and leaves records as the links and the matching rules say,
 * a second identical run changes nothing, nothing is announced, a dry run writes nothing, what it cannot
 * place is listed and nothing is guessed, a membership this system bills is left alone, and one run of a
 * source at a time.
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

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertFalse($run->dry_run);
        $this->assertSame(6, $run->made_count, 'Three people, one household and two memberships are made.');
        $this->assertSame(0, $run->changed_count);
        $this->assertSame(1, $run->unplaced_count, 'The membership on a plan nobody mapped is not placed.');
        $this->assertSame(0, $run->refused_count);
        $amber = $this->linked($source->recordId, ImportLinkKind::Person, 'c1', Person::class);
        $this->assertSame('Amber Sample', $amber->name);
        $this->assertSame($this->day(-12000), $amber->date_of_birth);
        $this->assertSame("amber-{$tail}@example.org", $this->app->make(PersonRecords::class)->email($amber)?->value);
        $this->assertSame('+1 555 0100 0001', $this->app->make(PersonRecords::class)->phone($amber)?->value);
        $birch = $this->linked($source->recordId, ImportLinkKind::Person, 'c2', Person::class);
        $cedar = $this->linked($source->recordId, ImportLinkKind::Person, 'c3', Person::class);
        $households = $this->app->make(Households::class);
        $household = $households->of($birch);
        $this->assertNotNull($household);
        $this->assertSame($birch->id, $households->payer($household)->id);
        $this->assertSame($household->id, $households->of($cedar)?->id);
        $amberMembership = $this->linked($source->recordId, ImportLinkKind::Membership, 'c1', Membership::class);
        $this->assertSame(MembershipBiller::ImportSource, $amberMembership->billed_by);
        $this->assertSame($single->id, $amberMembership->plan_id);
        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $amberMembership->id)->sole();
        $this->assertSame([$this->day(-20), $this->day(10), PeriodSource::Import], [$span->starts_on, $span->paid_through, $span->recorded_by]);
        $birchMembership = $this->linked($source->recordId, ImportLinkKind::Membership, 'c2', Membership::class);
        $this->assertSame($household->id, $birchMembership->household_id, 'A family plan covers the household.');
        $unplaced = $this->stored(ImportUnplacedRecord::class)->where('import_run_id', $run->id)->sole();
        $this->assertSame(['memberships', 'c3', 'No plan here is mapped to its plan.'], [$unplaced->kind, $unplaced->source_reference, $unplaced->reason]);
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
        $first = $this->importFrom($source);
        $this->assertSame(3, $first->made_count);
        $records = $this->recordCounts();
        $entries = $this->lastEntry();

        $second = $this->importFrom($source);

        $this->assertSame([0, 0, 3, 0, 0], [$second->made_count, $second->changed_count, $second->unchanged_count, $second->unplaced_count, $second->refused_count]);
        $this->assertSame($records, $this->recordCounts());
        $this->assertSame(0, $this->entriesAbout(['person', 'contactPoint', 'household', 'householdMember', 'membership', 'membershipPeriod', 'importLink'], $entries), 'Nothing but the run itself is written.');
    }

    public function test_a_change_at_the_source_is_brought_and_a_person_on_record_is_matched_by_email(): void
    {
        $source = $this->source();
        $onRecord = $this->people->person();
        $email = (string) $this->app->make(PersonRecords::class)->email($onRecord)?->value;
        $this->held->hold($source->name(), self::personRecord('m1', $onRecord->name, [ImportFields::EMAIL => strtoupper($email)]));
        $people = $this->rows('people');

        $matched = $this->importFrom($source);

        $this->assertSame([0, 1], [$matched->made_count, $matched->changed_count], 'Matched by email whatever its case, linked, and its address brought as the source writes it.');
        $this->assertSame($people, $this->rows('people'));
        $this->assertSame($onRecord->id, $this->linked($source->recordId, ImportLinkKind::Person, 'm1', Person::class)->id);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('m1', 'A New Name', [ImportFields::EMAIL => strtoupper($email)]));
        $renamed = $this->importFrom($source);

        $this->assertSame([0, 1, 0], [$renamed->made_count, $renamed->changed_count, $renamed->unchanged_count]);
        $this->assertSame('A New Name', $this->stored(Person::class)->whereKey($onRecord->id)->sole()->name);
    }

    public function test_nothing_is_announced_by_an_import(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $onRecord = $this->people->person();
        $email = (string) $this->app->make(PersonRecords::class)->email($onRecord)?->value;
        $this->held->hold(
            $source->name(),
            self::personRecord('n1', 'Ember Sample', [ImportFields::EMAIL => 'ember-'.$this->tail().'@example.org']),
            self::personRecord('n2', 'Changed Name', [ImportFields::EMAIL => $email]),
            self::membershipRecord('n1', 'n1', 'level-1', $this->day(-1), $this->day(29)),
        );
        $outbox = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');

        $run = $this->importFrom($source);

        $this->assertSame([2, 1], [$run->made_count, $run->changed_count]);
        $this->assertSame($outbox, $this->rows('hook_outbox'), 'No hook is written for what an import brings.');
        $this->assertSame($jobs, $this->rows('jobs'), 'No job is pushed.');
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

        $this->assertTrue($dry->dry_run);
        $this->assertSame(ImportRunState::Finished, $dry->state);
        $this->assertSame([2, 1], [$dry->made_count, $dry->unplaced_count], 'It counts what it would make, and what it could not place.');
        $this->assertSame($records, $this->recordCounts(), 'Nothing is written.');
        $this->assertSame(0, $this->entriesAbout(['person', 'contactPoint', 'membership', 'membershipPeriod', 'importLink'], $entries));
        $this->assertContains(['memberships', 1, 1], $this->comparison($dry), 'The comparison is of what a real run would leave.');
        $this->assertContains(["memberships on {$plan->name} that are good", 1, 1], $this->comparison($dry));
        $this->assertSame('It has no name.', $this->stored(ImportUnplacedRecord::class)->where('import_run_id', $dry->id)->sole()->reason);

        $real = $this->importFrom($source);
        $this->assertSame([$dry->made_count, $dry->unplaced_count], [$real->made_count, $real->unplaced_count], 'A real run does what the dry run said.');
    }

    public function test_an_ambiguous_record_is_listed_as_unplaced_and_no_person_is_made(): void
    {
        $source = $this->source();
        $email = 'shared-'.$this->tail().'@example.org';
        $records = $this->app->make(PersonRecords::class);
        foreach ([1, 2] as $n) {
            $records->create(new NewPerson(name: "Shared Sample {$n}", email: $email));
        }
        $this->held->hold($source->name(), self::personRecord('a1', 'Shared Sample', [ImportFields::EMAIL => $email]));
        $people = $this->rows('people');

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->made_count, $run->changed_count, $run->unplaced_count]);
        $this->assertSame($people, $this->rows('people'), 'Nobody is made and nobody is guessed.');
        $this->assertNull($this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'a1')->first());
        $unplaced = $this->stored(ImportUnplacedRecord::class)->where('import_run_id', $run->id)->sole();
        $this->assertSame(['people', 'a1', '2 people on record match it, and none is chosen for it.'], [$unplaced->kind, $unplaced->source_reference, $unplaced->reason]);
    }

    public function test_a_membership_this_system_is_in_charge_of_is_left_alone(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $holder = $this->people->person();
        $email = (string) $this->app->make(PersonRecords::class)->email($holder)?->value;
        $ours = $this->memberships->inGoodStanding($plan, $holder);
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $ours->id)->count();
        $this->held->hold(
            $source->name(),
            self::personRecord('o1', $holder->name, [ImportFields::EMAIL => $email]),
            self::membershipRecord('o1', 'o1', 'level-1', $this->day(-400), $this->day(-300)),
        );

        $run = $this->importFrom($source);

        $this->assertSame([0, 1, 1], [$run->made_count, $run->changed_count, $run->refused_count], 'The person is linked; the membership this system bills is refused.');
        $this->assertSame(MembershipBiller::Here, $this->stored(Membership::class)->whereKey($ours->id)->sole()->billed_by);
        $this->assertSame($spans, $this->stored(MembershipPeriod::class)->where('membership_id', $ours->id)->count(), 'No span is written to it.');
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $holder->id)->count(), 'No second membership is opened beside it.');
    }

    public function test_a_person_who_signs_in_here_keeps_their_own_details(): void
    {
        $source = $this->source();
        $person = $this->people->withSignIn();
        $email = (string) $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->held->hold($source->name(), self::personRecord('s1', 'Another Name', [ImportFields::EMAIL => $email]));

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->made_count, $run->changed_count, $run->refused_count]);
        $this->assertSame($person->name, $this->stored(Person::class)->whereKey($person->id)->sole()->name);
        $this->assertSame($person->id, $this->linked($source->recordId, ImportLinkKind::Person, 's1', Person::class)->id, 'They are linked, so their memberships can be placed.');
    }

    public function test_the_source_is_in_charge_of_the_details_of_a_person_it_brought_until_they_sign_in_here(): void
    {
        $source = $this->source();
        $signsIn = $this->people->withSignIn();
        $email = (string) $this->app->make(PersonRecords::class)->email($signsIn)?->value;
        $neverImported = $this->people->person();
        $this->held->hold($source->name(), self::personRecord('c1', 'Linden Charge Sample'), self::personRecord('c2', 'Another Name', [ImportFields::EMAIL => $email]));

        $this->importFrom($source);

        $charge = $this->app->make(ContactDetailsCharge::class);
        $this->assertTrue($charge->isInChargeElsewhere($this->linked($source->recordId, ImportLinkKind::Person, 'c1', Person::class)));
        $this->assertFalse($charge->isInChargeElsewhere($signsIn), 'A person who signs in here is in charge of their own details.');
        $this->assertFalse($charge->isInChargeElsewhere($neverImported));
    }

    public function test_two_runs_of_one_source_at_once_are_refused_and_a_run_is_worked_once(): void
    {
        $source = $this->source();
        $other = $this->source();
        $this->held->hold($source->name(), self::personRecord('t1', 'Grove Sample'));

        $waiting = $this->runs()->start($source, false, null, null);
        $second = $this->runs()->start($source, true, null, null);
        $elsewhere = $this->runs()->start($other, true, null, null, false);

        $this->assertInstanceOf(ImportRun::class, $waiting);
        $this->assertSame(ImportRunState::Waiting, $waiting->state);
        $this->assertInstanceOf(Refusal::class, $second);
        $this->assertSame(RefusalCode::RunInProgress, $second->code);
        $this->assertInstanceOf(ImportRun::class, $elsewhere, 'A run of another source is not held up.');
        $engine = $this->app->make(ImportEngine::class);
        $this->assertSame(ImportRunState::Finished, $engine->run($waiting->public_id)?->state);
        $this->assertNull($engine->run($waiting->public_id), 'A run already worked is left as it is.');
        $this->assertSame(1, $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->count(), 'Its one person was placed once.');
        $this->assertInstanceOf(ImportRun::class, $this->runs()->start($source, true, null, null, false), 'Once it has ended, another may start.');
    }

    public function test_a_run_left_running_by_a_worker_that_stopped_is_failed_at_the_next_start(): void
    {
        $source = $this->source();
        $stuck = $this->runs()->start($source, true, null, null, false);
        $this->assertInstanceOf(ImportRun::class, $stuck);
        $this->assertTrue($this->runs()->markRunning($stuck));

        $next = $this->runs()->start($source, true, null, null, false);

        $this->assertInstanceOf(ImportRun::class, $next);
        $failed = $this->stored(ImportRun::class)->whereKey($stuck->id)->sole();
        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame('Its worker stopped before it ended.', $failed->failure);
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
            $this->assertNotNull($run->finished_at);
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
        $iris = $this->linked($source->recordId, ImportLinkKind::Person, 'f1', Person::class);
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('f1', 'Iris Renamed'),
            self::personRecord('f2', 'Jade Renamed'),
            self::membershipRecord('f1', 'f1', 'level-1', $this->day(-2), $this->day(28)),
            self::membershipRecord('f2', 'f2', 'level-1', $this->day(-2), $this->day(28)),
        );

        $refresh = $this->importFrom($source, false, $iris);

        $this->assertSame($iris->id, $refresh->person_id);
        $this->assertSame([1, 1], [$refresh->made_count, $refresh->changed_count], 'The name is changed and her membership made.');
        $this->assertSame('Iris Renamed', $this->stored(Person::class)->whereKey($iris->id)->sole()->name);
        $this->assertSame('Jade Sample', $this->linked($source->recordId, ImportLinkKind::Person, 'f2', Person::class)->name);
        $this->assertNull($this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('kind', 'membership')->where('source_reference', 'f2')->first());
        $this->assertSame([['people', 1, 1], ['households', 0, 0], ['memberships', 1, 1]], array_slice($this->comparison($refresh), 0, 3));
    }

    /**
     * The local record a source's record is linked to.
     *
     * @template TModel of Model
     *
     * @param  ?int  $providerId  The source's provider record.
     * @param  ImportLinkKind  $kind  The kind.
     * @param  string  $outsideId  The source's id.
     * @param  class-string<TModel>  $model  The local record's model.
     * @return TModel
     */
    private function linked(?int $providerId, ImportLinkKind $kind, string $outsideId, string $model): object
    {
        $link = $this->stored(ImportLink::class)->where('provider_id', $providerId)->where('kind', $kind->value)->where('source_reference', $outsideId)->sole();

        return (new $model)->newQuery()->whereKey($link->localId())->sole();
    }

    /**
     * A run's comparison, as lines of measure, source and here.
     *
     * @param  ImportRun  $run  The run.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function comparison(ImportRun $run): array
    {
        return array_values($this->stored(ImportComparisonRow::class)->where('import_run_id', $run->id)->orderBy('position')->get()
            ->map(static fn (ImportComparisonRow $row): array => [$row->measure, $row->source_figure, $row->here_figure])->all());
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
     * The key of the newest audit entry, or 0 for none.
     */
    private function lastEntry(): int
    {
        return (int) DB::table('audit_entries')->max('id');
    }

    /**
     * How many audit entries about some kinds of record were written after one.
     *
     * @param  list<string>  $kinds  The kinds, as the trail names them.
     * @param  int  $after  The key of the entry they come after.
     */
    private function entriesAbout(array $kinds, int $after): int
    {
        return DB::table('audit_entries')->where('id', '>', $after)->whereIn('record_kind', $kinds)->count();
    }
}
