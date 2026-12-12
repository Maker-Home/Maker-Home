<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\People\ContactPointType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\GuardedImportSourcePlugin;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use App\Support\Tasks\SourceRollWriteDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Integrations\FakeImportSourcePlugin;
use Tests\Support\Settings\HeldByAnotherRunLock;

/**
 * The hourly write of the import source's roll in production (docs/design.md MIG-42, MIG-29, QUE-2),
 * through the registry and the guard to the fake source, with the clock stopped: each item of the task list
 * Out of step with the source is written as the roll says, its person linked where they had no link and
 * refreshed at once, and it leaves the task list; what is left for the membership role is not written; a
 * refused write is the plugin's fault and the next is written; a source that cannot be reached, or has no
 * key to write, stops the hour and says so once; a run of the source at work stops the job; while
 * writing is off nothing is sent and each item says what would be written; a person linked to two
 * records there is left; what was done for each person is kept once for each state, for the item; writing turned off while
 * the job is at work stops it at its next write; and a record found by the email address that another
 * person here is linked to is not written.
 */
final class WriteSourceRollTest extends SourceRollWritesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useSource(['class' => HeldImportSource::class, 'abilities' => ['readsPeople', 'readsMemberships', 'writesMemberships']]);
        $this->inEnvironment('production');
        $this->writing(true);
    }

    public function test_an_item_of_each_wanted_is_written_linked_refreshed_and_gone_from_the_task_list(): void
    {
        $today = $this->billingToday();
        [$lapsedThere, $inForce] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($lapsedThere, $inForce, MembershipTermDays::after($today, 10), false);
        [$suspended, $notInForce] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($suspended, $notInForce, MembershipTermDays::after($today, 10), true);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($suspended, 'A test of the roll.', ActedBy::person($this->people->person())));
        $joined = $this->payer();
        $added = $this->paidMembership($joined, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10));
        $this->mapPlan($added);
        $people = [$lapsedThere->public_id, $suspended->public_id, $joined->public_id];
        $this->assertSame($people, array_values(array_intersect($people, $this->itemIds())));
        $refreshes = array_map($this->refreshesOf(...), [$lapsedThere, $suspended, $joined]);

        $this->runJob();

        $writes = $this->fake()->writes();
        $this->assertEqualsCanonicalizing([SourceRollWanted::InForce, SourceRollWanted::NotInForce, SourceRollWanted::Added], array_map(static fn (RollWrite $write): SourceRollWanted => $write->wanted, $writes));
        $this->assertSame(3, $this->fake()->changes());
        $this->assertSame([], array_values(array_intersect($people, $this->itemIds())), 'Refreshed at once, the mirror agrees and each item leaves.');
        $links = $this->app->make(ImportLinks::class);
        $reference = $links->personReferences($this->sourceKey(), [$joined->id])[0] ?? '';
        $this->assertStringStartsWith(FakeImportSourcePlugin::ADDED, $reference, 'The person added is linked to the record the source made.');
        $this->assertTrue($links->isLinked($this->sourceKey(), ImportLinkType::Membership, $added->id), 'The refresh links the membership as the import links one.');
        $this->assertSame(['contact-'.$lapsedThere->public_id], $links->personReferences($this->sourceKey(), [$lapsedThere->id]), 'A person linked already gets no second link.');
        $this->assertSame(array_map(static fn (int $before): int => $before + 1, $refreshes), array_map($this->refreshesOf(...), [$lapsedThere, $suspended, $joined]), 'Each person written is refreshed once, at once.');
        $inForceWrite = array_values(array_filter($writes, static fn (RollWrite $write): bool => $write->wanted === SourceRollWanted::InForce))[0];
        $this->assertSame(['contact-'.$lapsedThere->public_id, MembershipTermDays::after($today, 10), null, null, null], [$inForceWrite->sourcePersonId, $inForceWrite->paidThrough, $inForceWrite->firstName, $inForceWrite->lastName, $inForceWrite->sourcePlanId], 'In force carries the last day paid here, and no name or level.');
        $addWrite = array_values(array_filter($writes, static fn (RollWrite $write): bool => $write->wanted === SourceRollWanted::Added))[0];
        $this->assertSame([$this->emailOf($joined), self::LEVEL, null], [$addWrite->email, $addWrite->sourcePlanId, $addWrite->paidThrough]);
        $this->assertSame($joined->legal_name, trim($addWrite->firstName.' '.$addWrite->lastName));

        $this->runJob();

        $this->assertCount(3, $this->fake()->writes(), 'A second run finds nothing out of step and writes nothing.');
    }

    public function test_a_household_member_who_does_not_pay_a_person_with_no_address_or_link_and_a_plan_with_no_one_level_are_left_in_the_task_list(): void
    {
        $today = $this->billingToday();
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->switchedHousehold($household, $payer, $adult, MembershipTermDays::after($today, 10));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($adult, 'A test of the roll.', ActedBy::person($this->people->person())));
        $noAddress = $this->payer();
        $this->mapPlan($this->paidMembership($noAddress, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10)));
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->stored(ContactPoint::class)->where('person_id', $noAddress->id)->where('type', ContactPointType::Email->value)->sole()->delete()));
        $this->assertNull($this->app->make(PersonRepository::class)->getEmail($noAddress));
        $unmapped = $this->payer();
        $this->paidMembership($unmapped, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10));
        $left = [$adult->public_id, $noAddress->public_id, $unmapped->public_id];
        $this->assertSame($left, array_values(array_intersect($left, $this->itemIds())));

        $this->runJob();

        $this->assertSame([], $this->fake()->writes(), 'Nothing is written for any of them.');
        $this->assertSame($left, array_values(array_intersect($left, $this->itemIds())), 'Each stays for the membership role.');
    }

    public function test_a_refused_write_is_the_plugins_fault_and_the_next_item_is_written(): void
    {
        $today = $this->billingToday();
        [$refused, $first] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($refused, $first, MembershipTermDays::after($today, 10), false);
        $this->fake()->refuseWritesAbout('contact-'.$refused->public_id, new Refusal(RefusalCode::InvalidArgument, 'The source refused the write.', 'A test of a refused write.'));
        $this->travel(5)->minutes();
        [$written, $second] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($written, $second, MembershipTermDays::after($today, 10), false);

        $this->runJob();
        $this->runJob();

        $this->assertSame(['contact-'.$refused->public_id, 'contact-'.$written->public_id, 'contact-'.$refused->public_id], array_map(static fn (RollWrite $write): ?string => $write->sourcePersonId, $this->fake()->writes()), 'The oldest first, and the next after the refusal; the next hour asks the refused one again.');
        $this->assertSame(1, $this->faultsOf("For person {$refused->public_id}: It refused with code invalidArgument. The source refused the write."), 'The fault names the person, and is recorded once.');
        $ids = $this->itemIds();
        $this->assertContains($refused->public_id, $ids, 'The refused item stays.');
        $this->assertNotContains($written->public_id, $ids);
        $last = $this->lastWriteOf($refused);
        $this->assertSame([SourceRollWriteOutcome::Refused, 'The source refused the write.'], [$last->outcome, $last->detail], 'The item says the source refused it, and why.');
        $this->assertSame(1, $this->keptRowsOf($refused), 'Kept once for one state, however many hours meet it.');
    }

    public function test_a_source_that_cannot_be_reached_stops_the_hour_and_is_a_fault_once(): void
    {
        $today = $this->billingToday();
        foreach ([1, 2] as $one) {
            [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
            $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
            $this->travel(5)->minutes();
        }
        $this->fake()->refuseWrites(new Refusal(RefusalCode::Unavailable, 'The source cannot be reached.', 'A test of a source that cannot be reached.'));

        $this->runJob();
        $this->runJob();

        $this->assertCount(2, $this->fake()->writes(), 'Each hour stops at its first write.');
        $this->assertSame(1, $this->faultsOf('It refused with code unavailable. The source cannot be reached.'), 'Said once while it holds.');
    }

    public function test_with_no_key_to_write_the_job_writes_nothing_and_says_so_once(): void
    {
        $today = $this->billingToday();
        [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
        $this->fake()->withoutWriteKey();

        $this->runJob();
        $this->runJob();

        $this->assertSame(0, $this->fake()->changes());
        $this->assertSame(1, $this->faultsOf('It refused with code unavailable. No key to write the roll is set.'));
        $this->assertContains($person->public_id, $this->itemIds());
    }

    public function test_a_run_of_the_source_at_work_stops_the_job(): void
    {
        $today = $this->billingToday();
        [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
        $this->swap(NamedLock::class, new HeldByAnotherRunLock($this->app->make(NamedLock::class), ImportRuns::RUN_LOCK.$this->sourceKey()));

        $this->runJob();

        $this->assertSame([], $this->fake()->writes());
        $this->assertContains($person->public_id, $this->itemIds());
    }

    /**
     * How many refreshes of a person the source has finished.
     *
     * @param  Person  $person  The person.
     */
    private function refreshesOf(Person $person): int
    {
        return DB::table('import_runs')->where('plugin_id', $this->sourceKey())->where('person_id', $person->id)->where('state', 'finished')->count();
    }

    public function test_with_writing_off_nothing_is_sent_and_each_item_says_what_would_be_written(): void
    {
        $today = $this->billingToday();
        [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
        $this->writing(false);

        $this->runJob();
        $this->runJob();

        $this->assertSame([], $this->fake()->writes(), 'Nothing is sent.');
        $last = $this->lastWriteOf($person);
        $this->assertSame([SourceRollWriteOutcome::WouldWrite, SourceRollWanted::InForce, MembershipTermDays::after($today, 10)], [$last->outcome, $last->wanted, $last->paidThrough]);
        $this->assertSame(1, $this->keptRowsOf($person), 'Kept once, not every hour.');
        [$worker, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $manager] = $this->signedIn([Permission::SystemTaskListEdit, Permission::SystemTaskListView]);
        $role = $this->stored(Role::class)->whereKey($this->stored(RoleGrant::class)->where('person_id', $worker->id)->sole()->role_id)->sole();
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.TaskListKey::SourceOutOfStep->value, ['roleIds' => [$role->public_id]], $manager)->assertStatus(200);
        $listed = $this->callOperation('GET', '/api/v1/taskLists/'.TaskListKey::SourceOutOfStep->value.'/tasks?limit=200', headers: $as);
        $listed->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $mine = array_values(array_filter((array) $listed->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $person->public_id));
        $this->assertSame(['outcome' => 'wouldWrite', 'wanted' => 'inForce', 'paidThrough' => MembershipTermDays::after($today, 10), 'detail' => null], ApiTestCase::withoutTags(array_diff_key($mine[0]['sourceRoll']['lastWrite'] ?? [], ['at' => true])), 'The task list\'s page is given it.');
    }

    public function test_a_person_linked_to_two_records_at_the_source_is_left_and_nothing_is_written(): void
    {
        $today = $this->billingToday();
        [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
        $this->linkPerson($person, 'contact-second-'.$person->public_id);

        $this->runJob();

        $this->assertSame([], $this->fake()->writes());
        $this->assertContains($person->public_id, $this->itemIds());
        $last = $this->lastWriteOf($person);
        $this->assertSame([SourceRollWriteOutcome::Left, 'The person is linked to more than one record at the source, and none is chosen.'], [$last->outcome, $last->detail]);
    }

    public function test_writing_turned_off_while_a_run_is_at_work_stops_it_at_its_next_write(): void
    {
        $today = $this->billingToday();
        foreach ([1, 2] as $one) {
            [$person, $membership] = $this->switched(MembershipTermDays::after($today, 10));
            $this->holdAtSource($person, $membership, MembershipTermDays::after($today, 10), false);
            $this->travel(5)->minutes();
        }
        $this->fake()->onEachWrite(function (): void {
            $this->writing(false);
        });

        $this->runJob();

        $this->assertCount(1, $this->fake()->writes(), 'The write after it was turned off is not sent.');
    }

    public function test_a_record_found_by_the_email_address_that_another_person_here_is_linked_to_is_not_written(): void
    {
        $today = $this->billingToday();
        $person = $this->payer();
        $membership = $this->fromSource($person, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10));
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->forgetPart();
        $this->sourceKeeps($membership, MembershipTermDays::after($today, 10), false);
        $taken = 'contact-taken-'.$person->public_id;
        $this->linkPerson($this->payer(), $taken);
        $this->app->make(HeldRecords::class)->hold(
            $this->source->name(),
            new ImportedRecord(ImportType::People, $taken, [ImportFields::NAME => $person->legal_name, ImportFields::EMAIL => $this->emailOf($person)]),
            new ImportedRecord(ImportType::Memberships, 'member-taken-'.$person->public_id, [ImportFields::PERSON_REFERENCE => $taken, ImportFields::PLAN_REFERENCE => self::LEVEL, ImportFields::PAID_THROUGH => MembershipTermDays::after($today, 10), ImportFields::IN_FORCE => false, ImportFields::RENEWS_AUTOMATICALLY => false, ImportFields::STANDING => 'lapsed']),
        );
        $this->assertSame([], $this->app->make(ImportLinks::class)->personReferences($this->sourceKey(), [$person->id]));
        $this->assertContains($person->public_id, $this->itemIds());

        $this->runJob();

        $this->assertSame([], $this->fake()->writes(), 'Nothing is written to a record another person here is linked to.');
        $this->assertSame(0, $this->fake()->changes());
        $this->assertSame([], $this->app->make(ImportLinks::class)->personReferences($this->sourceKey(), [$person->id]), 'The person is not linked to it.');
        $last = $this->lastWriteOf($person);
        $this->assertSame([SourceRollWriteOutcome::Refused, 'The record found at the source by this person\'s email address is linked to another person here, so nothing is written to it.'], [$last->outcome, $last->detail]);
    }

    /**
     * What the job last did for a person, as their item says it.
     *
     * @param  Person  $person  The person, in the task list.
     */
    private function lastWriteOf(Person $person): SourceRollWriteDetails
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SourceOutOfStep);
        $this->assertNotNull($declared);
        $last = $declared->reader()->find($person->publicId())?->sourceRoll?->lastWrite;
        $this->assertNotNull($last, 'The item says what the job last did.');

        return $last;
    }

    /**
     * How many rows the job kept for a person.
     *
     * @param  Person  $person  The person.
     */
    private function keptRowsOf(Person $person): int
    {
        return DB::table('source_roll_writes')->where('person_id', $person->id)->count();
    }

    /**
     * The test's fake source.
     */
    private function fake(): FakeImportSourcePlugin
    {
        return $this->app->make(HeldRecords::class)->sourceOf($this->source->name());
    }

    /**
     * How many faults of a write the source has with a summary.
     *
     * @param  string  $summary  The summary.
     */
    private function faultsOf(string $summary): int
    {
        return DB::table('plugin_faults')->where('plugin_id', $this->sourceKey())->where('action', GuardedImportSourcePlugin::WRITE_ACTION)->where('summary', $summary)->count();
    }

    /**
     * A household's membership the source billed, switched here today: the payer's record writes it, and
     * the adult is linked to the source with no record of their own.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  Its payer.
     * @param  Person  $adult  An adult in it.
     * @param  string  $paidThrough  Its last day paid at the source, `Y-m-d`.
     */
    private function switchedHousehold(Household $household, Person $payer, Person $adult, string $paidThrough): Membership
    {
        $this->savedFake($payer, $this->plugin);
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Family Plan '.$this->ids->next()->value,
            price: new Money(4000, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 4,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($this->today()), $paidThrough, plan: $plan, household: $household);
        $this->linkPerson($adult, 'contact-'.$adult->public_id);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->forgetPart();

        return $this->reread($membership);
    }
}
