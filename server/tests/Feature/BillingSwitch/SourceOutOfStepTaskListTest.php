<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\StatusCondition;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\BillingSwitch\SourceRollJudgedBy;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\People\SuppressionReason;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\BillingSwitch\SourceOutOfStepTaskList;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportLinks;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\PlanService;
use App\Services\Notifications\SuppressionListService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Imports\ImportedMembership;
use App\Support\Memberships\CoverStart;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\StatusConditions;
use App\Support\Refusal;
use App\Support\Stubs\WaitingStubs;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * The task list Out of step with the source (docs/design.md MIG-42, QUE-2, QUE-3), with the clock stopped:
 * each person a membership billed here covers is an item where their record at the import source, as its
 * last run brought it, shows them otherwise than it should: not in force while they stand good or in
 * grace, in force once the membership lapsed or ended, or they are suspended or held at pending, paid
 * through a day before the last day paid here or on it while in grace, and with no record at all for a
 * person who joined here. A household's people are judged one by one, each by their own record, or by
 * the payer's where the source keeps one for the whole household, and the item says which. It leaves once a run brings the record
 * as it should be. A membership the source bills is never an item, and nothing is while no source that
 * reads memberships is in use.
 */
final class SourceOutOfStepTaskListTest extends BillingSwitchTestCase
{
    public function test_the_part_declares_the_task_list_for_the_membership_role_and_nothing_waits_for_it(): void
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SourceOutOfStep);

        $this->assertNotNull($declared);
        $this->assertSame('Out of step with the source', $declared->name);
        $this->assertSame(['Membership'], $declared->startingRoles);
        $this->assertInstanceOf(SourceOutOfStepTaskList::class, $declared->reader());
        $this->assertNotContains('No part declares the task list sourceOutOfStep, so what belongs on it reaches nobody.', $this->app->make(WaitingStubs::class)->waiting());
    }

    public function test_a_membership_good_or_in_grace_is_an_item_while_the_source_has_it_not_in_force_and_none_where_it_agrees(): void
    {
        $today = $this->billingToday();
        [, $good] = $this->switched(MembershipTermDays::after($today, 10));
        [, $grace] = $this->switched(MembershipTermDays::after($today, -1));
        [, $agrees] = $this->switched(MembershipTermDays::after($today, 10));
        $this->sourceKeeps($good, MembershipTermDays::after($today, 10), false);
        $this->sourceKeeps($grace, MembershipTermDays::after($today, -1), false);

        $this->assertSame([SourceRollWanted::InForce, MembershipTermDays::after($today, 10), MembershipTermDays::after($today, 10)], $this->rollOf($good));
        $this->assertSame([SourceRollWanted::InForce, MembershipTermDays::after($today, -1), MembershipTermDays::after($today, -1)], $this->rollOf($grace));
        $this->assertNull($this->itemOf($agrees), 'In force there and paid through the same day: no item.');
        $item = $this->itemOf($good);
        $this->assertNotNull($item);
        $this->assertSame([TaskRecordType::Person, $this->holderOf($good)->public_id, $good->person_id], [$item->type, $item->recordId->value, $item->person?->id]);
        $ids = $this->itemIds();
        $this->assertContains($this->holderOf($good)->public_id, $ids, 'the whole list holds it as find does.');
        $this->assertNotContains($this->holderOf($agrees)->public_id, $ids);
    }

    public function test_a_membership_lapsed_or_ended_or_whose_person_is_suspended_is_an_item_while_the_source_has_it_in_force(): void
    {
        $today = $this->billingToday();
        [, $lapsing] = $this->switched(MembershipTermDays::after($today, -1));
        [, $ended] = $this->switched(MembershipTermDays::after($today, 10));
        [$suspended, $ofSuspended] = $this->switched(MembershipTermDays::after($today, 10));
        [, $stillGood] = $this->switched(MembershipTermDays::after($today, 10));
        $admin = $this->people->person();
        $this->assertInstanceOf(Membership::class, DB::transaction(fn (): Membership|Refusal => $this->app->make(MembershipRepository::class)->end($this->reread($ended), null, 'The member asked to leave.', ActedBy::person($admin))));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($suspended, 'A test of the roll.', ActedBy::person($admin)));
        $this->assertSame([SourceRollWanted::InForce, MembershipTermDays::after($today, -1), MembershipTermDays::after($today, -1)], $this->rollOf($lapsing), 'In grace, the source\'s day on the last day paid here has passed there too: it is behind.');

        // The plan's grace is seven days: the eighth day after the last paid day it lapses.
        $lapsesOn = MembershipTermDays::after($today, 7);
        $this->onDay($lapsesOn);

        foreach ([$lapsing, $ended, $ofSuspended] as $membership) {
            $this->assertSame(SourceRollWanted::NotInForce, $this->rollOf($membership)[0], 'Lapsed, ended or suspended, it is wanted not in force.');
        }
        $this->assertNull($this->itemOf($stillGood));
        $this->assertSame($this->app->make(MembershipDays::class)->startOf($lapsesOn)->getTimestamp(), $this->itemOf($lapsing)?->since->getTimestamp(), 'It holds since the day its standing changed, later than the run that brought its record.');
    }

    public function test_a_membership_of_a_person_the_source_does_not_know_is_an_item_to_add_there(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $joined = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10));

        $this->assertSame([SourceRollWanted::Added, null, MembershipTermDays::after($today, 10)], $this->rollOf($joined));
        $this->assertNull($this->itemOf($joined)?->sourceRoll?->judgedBy, 'Wanted added, they are judged by no record.');
    }

    public function test_a_source_paid_through_a_day_before_the_last_day_paid_here_is_an_item_and_on_or_after_it_none(): void
    {
        $today = $this->billingToday();
        [, $membership] = $this->switched(MembershipTermDays::after($today, -1));
        $this->assertNotNull($this->itemOf($membership), 'In grace, the source\'s day on the last day paid here is behind.');
        $this->runSchedule();
        $through = MembershipTermDays::lastOf(new BillingDay($today), $today);

        $this->assertSame([SourceRollWanted::InForce, MembershipTermDays::after($today, -1), $through], $this->rollOf($membership));
        $this->sourceKeeps($membership, MembershipTermDays::after($through, -1), true);
        $this->assertNotNull($this->itemOf($membership), 'A day behind is still behind.');
        $this->sourceKeeps($membership, $through, true);
        $this->assertNull($this->itemOf($membership), 'On the day paid here it agrees.');
        $this->sourceKeeps($membership, MembershipTermDays::after($through, 5), true);
        $this->assertNull($this->itemOf($membership), 'After it, it agrees too.');
    }

    public function test_a_membership_the_source_bills_is_never_an_item(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 10));
        $this->linkPerson($payer);
        $this->sourceKeeps($membership, MembershipTermDays::after($today, 10), false);

        $this->assertNull($this->itemOf($membership));
        $this->assertNotContains($payer->public_id, $this->itemIds());
    }

    public function test_no_membership_is_an_item_while_no_source_that_reads_memberships_is_in_use(): void
    {
        $today = $this->billingToday();
        [, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->sourceKeeps($membership, MembershipTermDays::after($today, 10), false);
        $this->assertNotNull($this->itemOf($membership));

        $this->enable($this->source->name(), PluginState::Off);
        $this->forgetPart();

        $this->assertNull($this->itemOf($membership));
        $this->assertNotContains($this->holderOf($membership)->public_id, $this->itemIds());
    }

    public function test_a_member_held_at_pending_is_an_item_while_the_source_has_them_in_force(): void
    {
        $today = $this->billingToday();
        [$held, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->assertNull($this->itemOf($membership), 'Good here and in force there.');
        $this->app->make(StatusConditions::class)->add(static fn (): StatusCondition => new class($held->id) implements StatusCondition
        {
            /**
             * @param  int  $personKey  The one person held, as an agreement not signed holds them.
             */
            public function __construct(private readonly int $personKey) {}

            /**
             * Hold the one person's covers at pending.
             *
             * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  The covers at each moment.
             * @return list<list<CoverStart>>
             */
            #[\Override]
            public function listPendingAt(array $asked): array
            {
                return array_map(fn (array $one): array => array_values(array_filter($one['covers'], fn (CoverStart $cover): bool => $cover->personKey === $this->personKey)), $asked);
            }
        });

        $this->assertSame(SourceRollWanted::NotInForce, $this->rollOf($membership)[0], 'Pending here, as the system\'s own standing says, they are wanted not in force there.');
    }

    public function test_a_households_people_are_judged_one_by_one_by_their_own_record_or_by_the_payers(): void
    {
        $today = $this->billingToday();
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $membership = $this->switchedHousehold($household, $payer, $adult, $minor, MembershipTermDays::after($today, 10));
        $this->assertSame([], array_values(array_intersect([$payer->public_id, $adult->public_id, $minor->public_id], $this->itemIds())), 'Everyone good here and in force there.');
        $admin = $this->people->person();
        foreach ([$adult, $minor] as $person) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test of the roll.', ActedBy::person($admin)));
        }

        $this->assertNull($this->itemOf($membership, $payer), 'The payer still stands good.');
        $this->assertSame(SourceRollWanted::NotInForce, $this->rollOf($membership, $adult)[0], 'Their own record is in force there.');
        $this->assertSame(SourceRollWanted::NotInForce, $this->rollOf($membership, $minor)[0], 'With no record of their own, the payer\'s record, in force, is theirs.');
        $this->assertSame(SourceRollJudgedBy::Person, $this->itemOf($membership, $adult)?->sourceRoll?->judgedBy, 'By their own record.');
        $this->assertSame(SourceRollJudgedBy::Household, $this->itemOf($membership, $minor)?->sourceRoll?->judgedBy, 'By the household\'s record, its payer\'s.');
        $this->ownRecord($membership, $adult, MembershipTermDays::after($today, 10), false);
        $this->assertNull($this->itemOf($membership, $adult), 'Their own record is ended there.');
        $this->assertNotNull($this->itemOf($membership, $minor), 'The payer\'s record still holds them in force.');
        $ids = $this->itemIds();
        $this->assertContains($minor->public_id, $ids);
        $this->assertNotContains($adult->public_id, $ids);
    }

    public function test_the_item_leaves_once_a_run_brings_the_record_as_it_should_be(): void
    {
        $today = $this->billingToday();
        [$payer, $membership] = $this->switched(MembershipTermDays::after($today, 10));
        $this->sourceKeeps($membership, MembershipTermDays::after($today, 10), false);
        $this->assertNotNull($this->itemOf($membership));

        $this->travel(1)->hours();
        $this->sourceKeeps($membership, MembershipTermDays::after($today, 10), true);
        $this->refresh($payer);

        $this->assertNull($this->itemOf($membership), 'The source agrees once the run brought the record in force.');
    }

    public function test_an_item_of_this_task_list_answers_what_the_source_should_show_and_another_task_list_s_item_answers_null(): void
    {
        $today = $this->billingToday();
        [$payer, $membership] = $this->switched(MembershipTermDays::after($today, -1));
        $email = (string) (new ContactPoint)->newQuery()->where('person_id', $payer->id)->where('for_messages', true)->where('type', 'email')->value('value');
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($email, SuppressionReason::Bounced, null)));
        $this->onDay(MembershipTermDays::after($today, 7));
        [$worker, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $manager] = $this->signedIn([Permission::SystemTaskListEdit, Permission::SystemTaskListView]);
        $role = $this->stored(Role::class)->whereKey($this->stored(RoleGrant::class)->where('person_id', $worker->id)->sole()->role_id)->sole();
        foreach ([TaskListKey::SourceOutOfStep, TaskListKey::Unreachable] as $taskList) {
            $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.$taskList->value, ['roleIds' => [$role->public_id]], $manager)->assertStatus(200);
        }

        $item = $this->itemIn(TaskListKey::SourceOutOfStep, $payer->public_id, $as);
        $unreachable = $this->itemIn(TaskListKey::Unreachable, $payer->public_id, $as);

        $this->assertSame(['type' => 'person', 'id' => $payer->public_id], ApiTestCase::withoutTags($item['record']));
        $this->assertSame($payer->public_id, $item['person']['id'] ?? null);
        $this->assertSame(['membershipId' => $membership->public_id, 'wanted' => 'notInForce', 'sourcePaidThrough' => MembershipTermDays::after($today, -1), 'paidThroughHere' => MembershipTermDays::after($today, -1), 'judgedBy' => 'person', 'lastWrite' => null], ApiTestCase::withoutTags($item['sourceRoll']));
        $this->assertArrayHasKey('sourceRoll', $unreachable);
        $this->assertNull($unreachable['sourceRoll'], 'A task of another list answers none.');
    }

    public function test_every_read_costs_the_same_however_many_memberships_households_and_people_are_billed_here(): void
    {
        $today = $this->billingToday();
        [$holder, $first] = $this->switched(MembershipTermDays::after($today, 10));
        $this->sourceKeeps($first, MembershipTermDays::after($today, 10), false);
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $this->switchedHousehold($household, $payer, $adult, $minor, MembershipTermDays::after($today, 10));
        $reader = $this->reader();
        $reader->list();
        $one = $this->statementsOf(static fn (): int => count($reader->list()));
        $findOne = $this->statementsOf(fn (): int => $reader->find($holder->publicId()) === null ? 0 : 1);
        $findMember = $this->statementsOf(fn (): int => $reader->find($minor->publicId()) === null ? 0 : 1);

        foreach ([1, 2] as $more) {
            [, $membership] = $this->switched(MembershipTermDays::after($today, 10 + $more));
            $this->sourceKeeps($membership, MembershipTermDays::after($today, 10 + $more), false);
            ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
            $this->switchedHousehold($household, $payer, $adult, $minor, MembershipTermDays::after($today, 10 + $more));
        }
        $reader = $this->reader();
        $reader->list();

        $this->assertSame($one, $this->statementsOf(static fn (): int => count($reader->list())));
        $this->assertSame($findOne, $this->statementsOf(fn (): int => $reader->find($holder->publicId()) === null ? 0 : 1));
        $this->assertSame($findMember, $this->statementsOf(fn (): int => $reader->find($minor->publicId()) === null ? 0 : 1));
    }

    /**
     * A membership the source billed, its person linked there, switched here today through the API.
     *
     * @param  string  $paidThrough  Its last day paid at the source, `Y-m-d`, which the source's record says too.
     * @return array{0: Person, 1: Membership} Its payer and holder, and the membership.
     */
    private function switched(string $paidThrough): array
    {
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($this->today()), $paidThrough);
        $this->linkPerson($payer);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->forgetPart();

        return [$payer, $this->reread($membership)];
    }

    /**
     * A household's membership the source billed, switched here today through the API: the payer's
     * record writes it, the adult has a record of their own, and the minor is linked to the source with
     * no record of their own, as where the source keeps one record for the household.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  Its payer.
     * @param  Person  $adult  An adult in it.
     * @param  Person  $minor  A minor in it.
     * @param  string  $paidThrough  Its last day paid at the source, `Y-m-d`, which each record says too.
     */
    private function switchedHousehold(Household $household, Person $payer, Person $adult, Person $minor, string $paidThrough): Membership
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
        $this->linkPerson($adult);
        $this->linkPerson($minor);
        $this->ownRecord($membership, $adult, $paidThrough, true);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->forgetPart();

        return $this->reread($membership);
    }

    /**
     * A record of a person's own of a membership at the source, linked to it and kept as a run keeps it.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $person  The person the record is of.
     * @param  string  $paidThrough  Its last paid day there, `Y-m-d`.
     * @param  bool  $inForce  Whether the source has it in force.
     */
    private function ownRecord(Membership $membership, Person $person, string $paidThrough, bool $inForce): void
    {
        $externalId = 'member-of-'.$person->public_id;
        $personReference = 'contact-'.$person->public_id;
        $this->asImport(function () use ($membership, $externalId, $personReference, $paidThrough, $inForce): bool {
            DB::transaction(fn (): mixed => $this->app->make(ImportLinks::class)->linkMembership($this->sourceKey(), $externalId, $membership->id, $personReference));

            return $this->app->make(ImportedMembershipRecords::class)->keep($this->sourceKey(), new ImportedMembership($externalId, $personReference, 'level-1', null, $paidThrough, null, true, $inForce, null, false));
        });
    }

    /**
     * Link a person to a record of people at the source, as an import does.
     *
     * @param  Person  $person  The person.
     */
    private function linkPerson(Person $person): void
    {
        $this->asImport(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(ImportLinks::class)->link($this->sourceKey(), ImportLinkType::Person, 'contact-'.$person->public_id, $person->id)));
    }

    /**
     * Keep what the source's record of a membership says now, as a run keeps it.
     *
     * @param  Membership  $membership  The membership, of one record of the source.
     * @param  string  $paidThrough  Its last paid day there, `Y-m-d`.
     * @param  bool  $inForce  Whether the source has it in force.
     */
    private function sourceKeeps(Membership $membership, string $paidThrough, bool $inForce): void
    {
        $link = $this->app->make(ImportLinks::class)->to($this->sourceKey(), ImportLinkType::Membership, $membership->id);
        $this->assertNotNull($link);
        $this->asImport(fn (): bool => $this->app->make(ImportedMembershipRecords::class)->keep($this->sourceKey(), new ImportedMembership($link->source_reference, (string) $link->person_reference, 'level-1', null, $paidThrough, null, true, $inForce, null, false)));
    }

    /**
     * The task list's reader, made afresh.
     */
    private function reader(): TaskListReader
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SourceOutOfStep);
        $this->assertNotNull($declared);

        return $declared->reader();
    }

    /**
     * The holder of a membership of one person.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->sole();
    }

    /**
     * The ids of every item of the task list.
     *
     * @return list<string>
     */
    private function itemIds(): array
    {
        return array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, $this->reader()->list());
    }

    /**
     * The item about a person a membership covers, while they are in the task list.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?Person  $person  The person; its holder when null.
     */
    private function itemOf(Membership $membership, ?Person $person = null): ?TaskDetails
    {
        return $this->reader()->find(($person ?? $this->holderOf($membership))->publicId());
    }

    /**
     * What the roll says of a person on their item, which must be there and name the membership.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?Person  $person  The person; its holder when null.
     * @return array{0: SourceRollWanted, 1: ?string, 2: ?string} What the source should show, the source's last paid day and the last day paid here.
     */
    private function rollOf(Membership $membership, ?Person $person = null): array
    {
        $roll = $this->itemOf($membership, $person)?->sourceRoll;
        $this->assertNotNull($roll, 'It is an item.');
        $this->assertSame($membership->public_id, $roll->membershipId->value, 'The item names the membership.');

        return [$roll->wanted, $roll->sourcePaidThrough, $roll->paidThroughHere];
    }

    /**
     * One item of a task list through the API, as a caller sees it.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  string  $id  The item's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function itemIn(TaskListKey $taskList, string $id, array $as): array
    {
        $response = $this->callOperation('GET', '/api/v1/taskLists/'.$taskList->value.'/tasks?limit=200', headers: $as);
        $response->assertStatus(200);
        $this->assertRespondsAsDeclared($response);
        foreach ((array) $response->json('items') as $item) {
            if (is_array($item) && $item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("The task list {$taskList->value} holds no task {$id}.");
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): int  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
