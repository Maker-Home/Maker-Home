<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipAnnouncements;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * endMembership (docs/design.md MEM-9, MEM-11, MEM-6, section 6.3): whoever may assign a membership
 * ends one early, assigned or paid for and billed here, with no money moved, at once or from a later
 * day, with the reauthentication an assignment asks for and a reason only admins read; the end is announced as `membership.ended` once, by the operation when it
 * comes true at once and by the daily job when its day comes. Standing follows from the end day and is
 * never stored.
 */
final class EndMembershipTest extends MembershipsTestCase
{
    /** What an admin who ends memberships holds: the assignment, and the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** The tables of the ledger, which ending a membership never writes. */
    private const array LEDGER_TABLES = ['invoices', 'invoice_lines', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'refunds', 'refund_lines', 'invoice_line_taxes', 'invoice_line_price_changes'];

    public function test_an_admin_ends_an_assigned_membership_at_once_with_a_reason_only_admins_read_and_it_is_announced_once(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, $this->fixture->day(60));
        $holder = $this->holderOf($membership);
        [, $asHolder] = $this->signedIn(person: $holder);

        $response = $this->callOperationFromRead('PUT', $this->path($membership), ['reason' => 'Assigned to the wrong person.'], $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('id', $membership->public_id)->assertJsonPath('standing', 'ended')
            ->assertJsonPath('endsOn', $this->fixture->day(-1))->assertJsonPath('paidThrough', $this->fixture->day(-1))->assertJsonPath('endReason', 'Assigned to the wrong person.')
            ->assertJsonPath('assignment.reason', 'Sample assignment.');
        $this->assertSame([['fresh' => 'recent', 'operation' => 'endMembership']], ApiTestCase::withoutTags(array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->reauthentications->asked)));
        $entry = DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', $membership->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$admin->public_id, 'endMembership'], [$entry->actor_person_id, $entry->operation_id]);
        $ended = $this->announced(HookName::MembershipEnded, $membership->public_id);
        $this->assertSame([['membershipId' => $membership->public_id, 'personId' => $holder->public_id, 'onDay' => $this->fixture->day(0), 'memberThroughAnother' => false]], ApiTestCase::withoutTags($ended));

        $own = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $asHolder)->assertStatus(200);
        $own->assertJsonPath('standing', 'ended');
        $own->assertJsonPath('assignedWithoutCharge', true);
        $this->assertArrayNotHasKey('assignment', (array) $own->json(), 'The holder reads neither reason.');
        $this->assertArrayNotHasKey('endReason', (array) $own->json());
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $asHolder)->assertStatus(200)->assertJsonPath('standing', 'ended');

        $this->app->make(MembershipAnnouncements::class)->announceChanges();
        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $membership->public_id), 'The daily job does not announce the end again.');
    }

    public function test_a_membership_assigned_today_and_ended_at_once_is_announced_and_assigned_again(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $wrong = $this->assigned($admin, null);
        $holder = $this->holderOf($wrong);

        $this->callOperationFromRead('PUT', $this->path($wrong), ['reason' => 'The wrong plan.', 'endsOn' => null], $as)->assertStatus(200)->assertJsonPath('standing', 'ended');
        $again = $this->app->make(Memberships::class)->assign($holder, $this->fixture->plan(), 'The right plan.', null, ActedBy::person($admin));

        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $wrong->public_id), 'A membership that was pending the day before still announces its end.');
        $this->assertInstanceOf(Membership::class, $again);
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $as)->assertStatus(200)->assertJsonPath('standing', 'good');
    }

    public function test_an_end_on_a_later_day_keeps_the_standing_until_then_and_the_daily_job_announces_it(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, null);

        $this->callOperationFromRead('PUT', $this->path($membership), ['reason' => 'Leaves at the end of the month.', 'endsOn' => $this->fixture->day(10)], $as)
            ->assertStatus(200)->assertJsonPath('standing', 'good')->assertJsonPath('endsOn', $this->fixture->day(10));
        $this->assertSame([], $this->announced(HookName::MembershipEnded, $membership->public_id));

        $this->travel(11)->days();
        $this->app->make(MembershipAnnouncements::class)->announceChanges();
        $this->app->make(MembershipAnnouncements::class)->announceChanges();

        $this->assertSame([$this->fixture->day(0)], array_column($this->announced(HookName::MembershipEnded, $membership->public_id), 'onDay'));
        [, $later] = $this->signedIn(self::ADMIN);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $later)->assertStatus(200)->assertJsonPath('standing', 'ended');
    }

    public function test_an_end_moves_earlier_from_yesterday_on_and_never_later_and_a_repeat_once_it_has_come_changes_nothing(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, $this->fixture->day(30));
        $path = $this->path($membership);

        foreach (['before yesterday' => $this->fixture->day(-2), 'not a day' => 'soon'] as $case => $day) {
            $this->callOperationFromRead('PUT', $path, ['reason' => 'No.', 'endsOn' => $day], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
            $this->assertSame($this->fixture->day(30), $this->endsOn($membership), $case);
        }
        $this->callOperationFromRead('PUT', $path, ['reason' => 'No.', 'endsOn' => $this->fixture->day(31)], $as)->assertStatus(422)->assertJsonPath('error.code', 'endOnlyEarlier');
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Ends sooner.', 'endsOn' => $this->fixture->day(5)], $as)->assertStatus(200)
            ->assertJsonPath('endsOn', $this->fixture->day(5))->assertJsonPath('paidThrough', $this->fixture->day(5));
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Later again.', 'endsOn' => $this->fixture->day(6)], $as)->assertStatus(422)->assertJsonPath('error.code', 'endOnlyEarlier');
        $this->assertSame($this->fixture->day(5), $this->endsOn($membership));

        $this->travel(10)->days();
        [, $later] = $this->signedIn(self::ADMIN);
        $entries = DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', $membership->public_id)->count();
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Ended already.'], $later)->assertStatus(200)->assertJsonPath('endsOn', $this->fixture->day(-5))
            ->assertJsonPath('endReason', 'Ends sooner.');
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Ended already.', 'endsOn' => $this->fixture->day(0)], $later)->assertStatus(422)->assertJsonPath('error.code', 'endOnlyEarlier');
        $this->assertSame($this->fixture->day(-5), $this->endsOn($membership));
        $this->assertSame($entries, DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', $membership->public_id)->count(), 'A repeat of an end that has come writes nothing.');
    }

    public function test_an_admin_ends_a_paid_membership_at_once_with_no_money_moved_and_it_is_announced_once(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $paid = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($paid);
        [, $asHolder] = $this->signedIn(person: $holder);
        $ledger = $this->ledgerRows();

        $this->callOperationFromRead('PUT', $this->path($paid), ['reason' => 'Ended for cause.'], $as)->assertStatus(200)
            ->assertJsonPath('standing', 'ended')->assertJsonPath('endsOn', $this->fixture->day(-1))->assertJsonPath('assignment', null)->assertJsonPath('endReason', 'Ended for cause.');

        $this->assertSame($this->fixture->day(-1), $this->endsOn($paid));
        $this->assertSame($ledger, $this->ledgerRows(), 'Ending moves no money: no row is written on the ledger.');
        $this->assertSame([['membershipId' => $paid->public_id, 'personId' => $holder->public_id, 'onDay' => $this->fixture->day(0), 'memberThroughAnother' => false]], $this->announced(HookName::MembershipEnded, $paid->public_id));
        $own = $this->callOperation('GET', '/api/v1/memberships/'.$paid->public_id, headers: $asHolder)->assertStatus(200)->assertJsonPath('standing', 'ended');
        $this->assertArrayNotHasKey('endReason', (array) $own->json(), 'The holder does not read the reason.');
        $this->callOperationFromRead('PUT', $this->path($paid), ['reason' => 'Later.', 'endsOn' => $this->fixture->day(5)], $as)->assertStatus(422)->assertJsonPath('error.code', 'endOnlyEarlier');
    }

    public function test_a_paid_membership_ended_on_a_later_day_keeps_its_standing_until_then(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $paid = $this->fixture->inGoodStanding();

        $this->callOperationFromRead('PUT', $this->path($paid), ['reason' => 'Moving away.', 'endsOn' => $this->fixture->day(5)], $as)->assertStatus(200)
            ->assertJsonPath('standing', 'good')->assertJsonPath('endsOn', $this->fixture->day(5));
        $this->callOperationFromRead('PUT', $this->path($paid), ['reason' => 'Later.', 'endsOn' => $this->fixture->day(6)], $as)->assertStatus(422)->assertJsonPath('error.code', 'endOnlyEarlier');
        $this->assertSame([], $this->announced(HookName::MembershipEnded, $paid->public_id));
    }

    public function test_a_membership_the_import_source_bills_is_refused_and_unchanged(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $imported = $this->actors->actingAs(self::importActor(), fn (): Membership => $this->accepted($this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource))));

        $this->callOperationFromRead('PUT', $this->path($imported), ['reason' => 'No.'], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertNull($this->endsOn($imported));
    }

    public function test_ending_needs_the_permission_a_reauthentication_a_reason_and_no_undeclared_field_and_another_person_s_is_not_found(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, null);
        $holder = $this->holderOf($membership);
        [, $asHolder] = $this->signedIn(person: $holder);
        $path = $this->path($membership);
        $unknown = '/api/v1/memberships/'.$this->unknownId()->value.'/end';

        $own = $this->callOperationFromRead('PUT', $path, ['reason' => 'My own.'], $asHolder)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($this->callOperationFromRead('PUT', $unknown, ['reason' => 'My own.'], $asHolder)->getContent(), $own->getContent(), 'A holder learns nothing of which ids exist.');
        $this->callOperationFromRead('PUT', $unknown, ['reason' => 'Nothing.'], $as)->assertStatus(404);
        $this->callOperationFromRead('PUT', $path, [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Extra.', 'refund' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refund']]]);
        $this->reauthentications->given = false;
        $this->callOperationFromRead('PUT', $path, ['reason' => 'No reauthentication.'], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertNull($this->endsOn($membership));
        $this->assertSame([], $this->announced(HookName::MembershipEnded, $membership->public_id));
    }

    public function test_a_membership_ended_early_is_paid_through_its_end_and_ordered_by_it(): void
    {
        [$admin, $as] = $this->signedIn([...self::ADMIN, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $plan = $this->fixture->plan();
        $endedEarly = $this->accepted($this->app->make(Memberships::class)->assign($this->people->person(), $plan, 'Long.', $this->fixture->day(60), ActedBy::person($admin)));
        $short = $this->accepted($this->app->make(Memberships::class)->assign($this->people->person(), $plan, 'Short.', $this->fixture->day(10), ActedBy::person($admin)));
        $open = $this->assigned($admin, null);

        $this->callOperationFromRead('PUT', $this->path($endedEarly), ['reason' => 'Left early.', 'endsOn' => $this->fixture->day(3)], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->path($open), ['reason' => 'Left.', 'endsOn' => $this->fixture->day(20)], $as)->assertStatus(200)->assertJsonPath('paidThrough', $this->fixture->day(20));

        $listed = $this->callOperation('GET', '/api/v1/memberships?planId='.$plan->public_id.'&sort=paidThrough', headers: $as)->assertStatus(200);
        $this->assertSame([$endedEarly->public_id => $this->fixture->day(3), $short->public_id => $this->fixture->day(10)], array_column((array) $listed->json('items'), 'paidThrough', 'id'));
    }

    public function test_a_family_membership_ended_at_once_covers_the_household_no_longer(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->assignedFamily($admin);
        [, $asPayer] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('plan.id', $this->planOf($membership)->public_id);

        $this->callOperationFromRead('PUT', $this->path($membership), ['reason' => 'The household left.'], $as)->assertStatus(200)->assertJsonPath('standing', 'ended');

        [, $asPayerAgain] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $asPayerAgain)->assertStatus(200)->assertJsonPath('plan', null);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $as)->assertStatus(200)->assertJsonPath('standing', 'ended');
    }

    public function test_the_same_end_sent_twice_is_written_and_announced_once(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, null);
        $body = ['reason' => 'Sent twice.'];

        $first = $this->callOperationFromRead('PUT', $this->path($membership), $body, $as)->assertStatus(200);
        $second = $this->callOperationFromRead('PUT', $this->path($membership), $body, $as)->assertStatus(200);

        $this->assertSame($first->json('endsOn'), $second->json('endsOn'));
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', $membership->public_id)->where('action', 'updated')->count());
        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $membership->public_id));
    }

    public function test_a_suspended_holder_s_ended_family_membership_no_longer_names_the_household_s_plan(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        ['membership' => $paid, 'household' => $household, 'payer' => $payer] = $this->fixture->family();
        // A second membership of the household is a paid one, since a person a membership covers is assigned no other.
        $assigned = $this->paidFor($household, $payer);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($payer, 'For the test.', ActedBy::person($admin)));
        $this->assertSame($this->planOf($assigned)->id, $this->householdPlanId($household), 'Suspended, the newest still covers the household.');

        $this->callOperationFromRead('PUT', $this->path($assigned), ['reason' => 'Ended while suspended.'], $as)->assertStatus(200);

        $this->assertSame($this->planOf($paid)->id, $this->householdPlanId($household), 'The ended one covers it no longer, suspended or not.');
        $this->callOperationFromRead('PUT', $this->path($this->paidFor($household, $payer)), ['reason' => 'And this one.'], $as)->assertStatus(200);
        $this->assertSame($this->planOf($paid)->id, $this->householdPlanId($household));
    }

    public function test_the_payer_and_a_household_adult_are_refused_as_the_holder_is(): void
    {
        [$admin] = $this->signedIn(self::ADMIN);
        ['membership' => $membership, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->assignedFamily($admin);
        $unknown = '/api/v1/memberships/'.$this->unknownId()->value.'/end';

        foreach (['the holder, who pays' => $payer, 'an adult of the household' => $adult, 'a person under 18 of the household' => $minor] as $who => $person) {
            [, $asThem] = $this->signedIn(person: $person);
            $refused = $this->callOperationFromRead('PUT', $this->path($membership), ['reason' => 'Not mine to end.'], $asThem)->assertStatus(403);
            $this->assertSame($this->callOperationFromRead('PUT', $unknown, ['reason' => 'Not mine to end.'], $asThem)->getContent(), $refused->getContent(), $who);
        }
        $this->assertNull($this->endsOn($membership));
    }

    /**
     * A family membership an admin assigned today to a household's payer, covering the household.
     *
     * @param  Person  $admin  The admin.
     * @return array{membership: Membership, household: Household, payer: Person, adult: Person, minor: Person}
     */
    private function assignedFamily(Person $admin): array
    {
        $household = $this->people->household();
        $membership = $this->accepted($this->app->make(Memberships::class)->assign($household['payer'], $this->fixture->plan(4), 'Sample family assignment.', null, ActedBy::person($admin)));

        return ['membership' => $membership, ...$household];
    }

    /**
     * The row key of the plan a household's account is on now, as the one decider answers it.
     *
     * @param  Household  $household  The household.
     */
    private function householdPlanId(Household $household): ?int
    {
        return $this->app->make(MembershipStandings::class)->householdPlanNow($household)?->id;
    }

    /**
     * A membership's plan.
     *
     * @param  Membership  $membership  The membership.
     */
    private function planOf(Membership $membership): Plan
    {
        return $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
    }

    /**
     * A membership an admin assigned today.
     *
     * @param  Person  $admin  The admin.
     * @param  ?string  $endsOn  Its last day, or null for none.
     */
    private function assigned(Person $admin, ?string $endsOn): Membership
    {
        return $this->accepted($this->app->make(Memberships::class)->assign($this->people->person(), $this->fixture->plan(), 'Sample assignment.', $endsOn, ActedBy::person($admin)));
    }

    /**
     * A paid membership of a household on a family plan, from ten days ago to twenty days on.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  Its payer, who holds it.
     */
    private function paidFor(Household $household, Person $payer): Membership
    {
        $memberships = $this->app->make(Memberships::class);
        $membership = $this->accepted($memberships->open(new NewMembership($payer, $this->fixture->plan(4), household: $household)));
        $this->assertInstanceOf(MembershipPeriod::class, $memberships->recordPeriod($membership, $this->fixture->day(-10), $this->fixture->day(20), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A write's membership, failing the test on a refusal.
     *
     * @param  Membership|Refusal  $written  What the write answered.
     */
    private function accepted(Membership|Refusal $written): Membership
    {
        $this->assertInstanceOf(Membership::class, $written);

        return $written;
    }

    /**
     * How many rows each table of the ledger holds.
     *
     * @return array<string, int>
     */
    private function ledgerRows(): array
    {
        $rows = [];
        foreach (self::LEDGER_TABLES as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }

    /**
     * The path that ends a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function path(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/end';
    }

    /**
     * A membership's last day as stored.
     *
     * @param  Membership  $membership  The membership.
     */
    private function endsOn(Membership $membership): ?string
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->firstOrFail()->ends_on;
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }
}
