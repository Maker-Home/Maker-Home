<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportLinkColumns;
use App\Services\Imports\PeopleImport;
use App\Services\Memberships\MembershipStatusService;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * What the import writes through the other parts, and how it answers when they refuse (MIG-3, MIG-25, MIG-29,
 * MEM-6, MEM-17, SEC-10).
 */
final class ImportWritersTest extends ImportsTestCase
{
    private HouseholdRepository $households;

    private string $mail;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->households = $this->app->make(HouseholdRepository::class);
        $this->mail = $this->tail();
    }

    public function test_a_membership_the_writer_refuses_is_listed_with_its_words_and_counted_once(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['pair' => $this->memberships->plan(2)]);
        $this->held->hold($source->name(), $this->person('r1', 'b1', true), $this->person('r2', 'b1', false), $this->person('r3', 'b1', false), self::membershipRecord('r1:pair', 'r1', 'pair', $this->day(-5), $this->day(25)));

        $run = $this->importFrom($source);

        $this->assertContains(['memberships', 'r1:pair', 'This plan cannot cover that household. The plan covers 2 and the household has 3.', $this->linked($source, 'r1')->id], $this->differencesOf($run));
        $this->assertSame(1, $run->refusedCount, 'Counted once, as refused.');
    }

    public function test_a_household_the_people_part_refuses_is_listed_with_its_words(): void
    {
        $source = $this->source();
        $signsIn = $this->signsInHere();
        $this->actors->actingAs(FakeActorContext::person(), fn (): Household|Refusal => DB::transaction(fn (): Household|Refusal => $this->households->create($signsIn)));
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($signsIn)?->value;
        $this->held->hold($source->name(), $this->person('c1', 'b1', true), self::personRecord('c2', 'Sample c2', [ImportFields::EMAIL => $email, ImportFields::HOUSEHOLD_REFERENCE => 'b1', ImportFields::HOUSEHOLD_PAYER => false]));

        $run = $this->importFrom($source);

        $this->assertContains([ImportTally::HOUSEHOLD_TYPE, 'b1', 'That person is already paid for in another household.', null], $this->differencesOf($run));
        $this->assertSame(2, $run->refusedCount, 'The person who signs in here, and the household.');
    }

    public function test_a_household_a_person_who_signs_in_here_joined_in_the_run_that_matched_them_is_listed_by_them(): void
    {
        $source = $this->source();
        $signsIn = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($signsIn)?->value;
        $this->held->hold($source->name(), $this->person('m1', 'b1', true), self::personRecord('m2', 'Sample m2', [ImportFields::EMAIL => $email, ImportFields::HOUSEHOLD_REFERENCE => 'b1', ImportFields::HOUSEHOLD_PAYER => false]));

        $run = $this->importFrom($source);

        $this->assertSame($this->households->findForPerson($signsIn)?->id, $this->households->findForPerson($this->linked($source, 'm1'))?->id, 'The run places them and does not wait.');
        $this->assertSame([
            [ImportTally::HOUSEHOLD_TYPE, 'b1', 'This household was created here to follow the source.', null],
            [ImportTally::HOUSEHOLD_TYPE, 'b1', 'They sign in here, were matched by email address in this run, and are now in this household.', $signsIn->id],
        ], $this->differencesOf($run));
        $later = $this->importFrom($source);
        $this->assertSame([], $this->differencesOf($later), 'A later run follows the source with nothing to look at.');
    }

    public function test_a_refresh_of_a_households_member_brings_the_days_of_its_payers_record(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['fam' => $this->memberships->plan(4)]);
        $this->held->hold($source->name(), $this->person('f1', 'b1', true), $this->person('f2', 'b1', false), self::membershipRecord('f1:fam', 'f1', 'fam', $this->day(-5), $this->day(25)), self::membershipRecord('f2:fam', 'f2', 'fam', $this->day(-5), $this->day(25)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->person('f1', 'b1', true), $this->person('f2', 'b1', false), self::membershipRecord('f1:fam', 'f1', 'fam', $this->day(-5), $this->day(55)), self::membershipRecord('f2:fam', 'f2', 'fam', $this->day(-5), $this->day(55)));

        $this->importFrom($source, false, $this->linked($source, 'f2'));

        $status = $this->app->make(MembershipStatusService::class)->getStatusOnDate($this->linked($source, 'f2'), $this->day(40));
        $this->assertSame(MembershipStatus::Good, $status->status, 'The shared membership is brought up to date from the payer\'s record.');
    }

    public function test_a_source_that_moves_both_days_earlier_corrects_every_span_that_reads_later(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['one' => $this->memberships->plan()]);
        $this->held->hold($source->name(), $this->person('e1', null, false), self::membershipRecord('e1:one', 'e1', 'one', $this->day(-10), $this->day(50)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->person('e1', null, false), self::membershipRecord('e1:one', 'e1', 'one', $this->day(-20), $this->day(5)));

        $this->importFrom($source);

        $membership = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', 'e1:one')->sole()->localId())->sole();
        $memberships = $this->app->make(MembershipRepository::class);
        $read = array_map(static fn (MembershipPeriod $period): array => [$period->starts_on, $memberships->getPaidThrough($period)], $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all());
        $this->assertSame([[$this->day(-10), $this->day(5)], [$this->day(-20), $this->day(5)]], array_values($read), 'The span with the old first day is corrected too.');
        $this->assertNotSame(MembershipStatus::Good, $this->app->make(MembershipStatusService::class)->getStatusOnDate($this->linked($source, 'e1'), $this->day(40))->status);
    }

    public function test_standing_is_read_by_each_spans_own_day_while_the_corrections_migration_is_pending(): void
    {
        $membership = $this->memberships->inGoodStanding();
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $aside = 'membership_period_corrections_aside_'.strtolower($this->ids->next()->value);
        $window = $this->app->make(MigrationWindow::class);
        $statuses = $this->app->make(MembershipStatusService::class);
        $memberships = $this->app->make(MembershipRepository::class);
        $period = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->firstOrFail();

        [$status, $paidThrough, $listed] = DB::transaction(static function () use ($window, $aside, $statuses, $memberships, $holder, $period): array {
            $window->during(static fn (): bool => DB::statement('ALTER TABLE membership_period_corrections RENAME TO '.$aside));
            $answer = [$statuses->getStatusNow($holder)->status, $memberships->getPaidThrough($period), DB::table('people')->where('id', $holder->id)->count()];
            $window->during(static fn (): bool => DB::statement('ALTER TABLE '.$aside.' RENAME TO membership_period_corrections'));

            return $answer;
        });

        $this->assertSame(MembershipStatus::Good, $status);
        $this->assertSame($period->paid_through, $paidThrough);
        $this->assertSame(1, $listed, 'The transaction around the reads is still usable.');
    }

    public function test_links_read_as_live_and_a_hand_unlink_is_refused_while_the_link_end_migration_is_pending(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('w1', 'Pending Sample'), self::membershipRecord('w1:one', 'w1', 'one', $this->day(-5), $this->day(25)));
        $this->importFrom($source);
        $person = $this->linked($source, 'w1');
        $membership = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'w1:one')->sole()->localId())->sole();
        $window = $this->app->make(MigrationWindow::class);
        $app = $this->app;
        // The link columns and the services built remember what they saw, so both are forgotten around the rename.
        $forget = $this->forgetBuiltServices(...);

        [$charged, $brought, $unlinked, $listed] = DB::transaction(static function () use ($window, $app, $forget, $source, $person, $membership): array {
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN ended_at TO ended_at_aside'));
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN person_reference TO person_reference_aside'));
            $app->forgetInstance(ImportLinkColumns::class);
            $forget();
            $links = $app->make(HandLinks::class);
            $answer = [
                $app->make(ContactDetailsOwnership::class)->isManagedExternally($person),
                $app->make(MembershipImportFreshness::class)->getLastImportedAt([$membership])[$membership->id] !== null,
                $links->unlinkPerson($source, $person),
                $app->make(MembershipRepository::class)->views([$membership])[0]->status,
            ];
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN ended_at_aside TO ended_at'));
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN person_reference_aside TO person_reference'));

            return $answer;
        });

        $this->assertTrue($charged, 'Every link reads as live.');
        $this->assertTrue($brought);
        $this->assertSame(MembershipStatus::Good, $listed);
        $this->assertInstanceOf(Refusal::class, $unlinked);
        $this->assertSame(RefusalCode::Unavailable, $unlinked->code);
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'w1')->sole()->ended_at, 'Nothing was ended.');
    }

    public function test_the_hand_links_are_refused_and_nothing_is_ended_while_only_the_person_of_a_link_is_pending(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['one' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('w2', 'Halfway Sample'), self::membershipRecord('w2:one', 'w2', 'one', $this->day(-5), $this->day(25)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('w2', 'Halfway Sample'));
        $this->importFrom($source);
        $person = $this->linked($source, 'w2');
        $other = $this->people->person();
        $window = $this->app->make(MigrationWindow::class);
        $app = $this->app;
        // The link columns and the services built remember what they saw, so both are forgotten around the rename.
        $forget = $this->forgetBuiltServices(...);

        $answers = DB::transaction(static function () use ($window, $app, $forget, $source, $person, $other): array {
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN person_reference TO person_reference_aside'));
            $app->forgetInstance(ImportLinkColumns::class);
            $forget();
            $links = $app->make(HandLinks::class);
            $answer = [
                $links->unlinkPerson($source, $person),
                $links->linkPerson($source, 'w2', $other),
            ];
            $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links RENAME COLUMN person_reference_aside TO person_reference'));

            return $answer;
        });

        foreach ($answers as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Unavailable, $refused->code);
        }
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->whereNotNull('ended_at')->count(), 'Nothing was ended.');
    }

    public function test_while_the_migration_that_lets_a_link_end_as_gone_is_pending_a_run_ends_nothing_as_gone_and_lists_it(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['one' => $this->memberships->plan()]);
        $kept = [self::personRecord('w4', 'Staying Sample'), self::membershipRecord('w4:one', 'w4', 'one', $this->day(-5), $this->day(25))];
        $this->held->hold($source->name(), self::personRecord('w3', 'Leaving Sample'), self::membershipRecord('w3:one', 'w3', 'one', $this->day(-5), $this->day(25)), ...$kept);
        $this->importFrom($source);
        $person = $this->linked($source, 'w3');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$kept);
        $window = $this->app->make(MigrationWindow::class);
        // Other tests' links may have ended as gone already, so the check as it stood is put back without reading them.
        $check = static fn (string $ends): bool => $window->during(static fn (): bool => DB::statement('ALTER TABLE import_links DROP CONSTRAINT import_links_end_known')
            && DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_end_known CHECK ((ended_at IS NULL) = (end_type IS NULL) AND (end_type IS NULL OR end_type IN ({$ends}))) NOT VALID"));
        $check("'undone', 'leftHousehold', 'movedPlan', 'notInForce'");
        $this->app->forgetInstance(ImportLinkColumns::class);
        $this->forgetBuiltServices();
        try {
            $run = $this->importFrom($source);
        } finally {
            $check("'undone', 'leftHousehold', 'movedPlan', 'notInForce', 'gone'");
            $this->app->forgetInstance(ImportLinkColumns::class);
            $this->forgetBuiltServices();
        }

        $this->assertContains(['people', 'w3', sprintf(PeopleImport::UPGRADE_PENDING, 'their record'), $person->id], $this->differencesOf($run));
        $this->assertContains(['memberships', 'w3:one', sprintf(PeopleImport::UPGRADE_PENDING, 'this membership'), $person->id], $this->differencesOf($run));
        $this->assertSame(2, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->whereIn('source_reference', ['w3', 'w3:one'])->whereNull('ended_at')->count(), 'Nothing was ended.');
        $this->assertNull($this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'w3:one')->sole()->localId())->sole()->ends_on);
    }

    public function test_a_household_is_closed_only_once_its_payer_is_alone_and_a_place_starts_in_order(): void
    {
        $payer = $this->people->person();
        $other = $this->people->person();
        $household = $this->write(fn (): Household|Refusal => $this->households->create($payer, $this->day(-30)));
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($this->write(fn (): true|Refusal => $this->households->add($household, $other, $this->day(5))));

        $refused = $this->write(fn (): true|Refusal => $this->households->close($household));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertSame($this->day(-30), $this->place($payer, $household)->first_day);
        $this->assertSame($this->day(0), $this->place($other, $household)->first_day, 'A day after today is today.');
        $this->assertTrue($this->write(fn (): true|Refusal => $this->households->remove($household, $other)));
        $this->assertTrue($this->write(fn (): true|Refusal => $this->households->close($household)));
        $this->assertNull($this->households->findForPerson($payer));
        $this->assertSame($this->day(0), $this->place($payer, $household)->last_day);

        $next = $this->write(fn (): Household|Refusal => $this->households->create($other, $this->day(-90)));
        $this->assertInstanceOf(Household::class, $next);
        $this->assertSame($this->day(0), $this->place($other, $next)->first_day, 'Never before the last day of their last place.');
    }

    /**
     * A person's record in a group or none.
     *
     * @param  string  $id  The source's id.
     * @param  ?string  $group  The group; null for none.
     * @param  bool  $pays  Whether they pay for it.
     */
    private function person(string $id, ?string $group, bool $pays): ImportedRecord
    {
        return self::personRecord($id, "Sample {$id}", [ImportFields::EMAIL => "{$id}-{$this->mail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => $group, ImportFields::HOUSEHOLD_PAYER => $pays]);
    }

    /**
     * The person a source's record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function linked(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole()->localId())->sole();
    }

    /**
     * A person's latest place in a household.
     *
     * @param  Person  $person  The person.
     * @param  Household  $household  The household.
     */
    private function place(Person $person, Household $household): HouseholdMember
    {
        return $this->stored(HouseholdMember::class)->where('person_id', $person->id)->where('household_id', $household->id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * Run a write of the people part as a person, in a transaction.
     *
     * @template TAnswer
     *
     * @param  \Closure(): TAnswer  $write  The write.
     * @return TAnswer
     */
    private function write(\Closure $write): mixed
    {
        return $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction($write));
    }
}
