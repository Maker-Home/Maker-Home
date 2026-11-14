<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipAnnouncements;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * endMembership (docs/design.md MEM-11, MEM-6, section 6.3): whoever may assign a membership ends an
 * assigned one early, at once or from a later day, with the fresh proof an assignment asks for and a
 * reason only admins read; the end is announced as `membership.ended` once, by the operation when it
 * comes true at once and by the daily job when its day comes. Standing follows from the end day and is
 * never stored.
 */
final class EndMembershipTest extends MembershipsTestCase
{
    /** What an admin who ends memberships holds: the assignment, and the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersMembershipAssign, Permission::MembersMembershipView, Permission::MembersPersonView, Permission::MembersPersonViewAdmin];

    public function test_an_admin_ends_an_assigned_membership_at_once_with_a_reason_only_admins_read_and_it_is_announced_once(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, $this->fixture->day(60));
        $holder = $this->holderOf($membership);
        [, $asHolder] = $this->signedIn(person: $holder);

        $response = $this->callOperation('PUT', $this->path($membership), ['reason' => 'Assigned to the wrong person.'], $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('id', $membership->public_id)->assertJsonPath('standing', 'ended')
            ->assertJsonPath('endsOn', $this->fixture->day(-1))->assertJsonPath('assignment.endReason', 'Assigned to the wrong person.')
            ->assertJsonPath('assignment.reason', 'Sample assignment.');
        $this->assertSame([['fresh' => 'recent', 'operation' => 'endMembership']], array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->proofs->asked));
        $entry = DB::table('audit_entries')->where('record_kind', 'membership')->where('record_public_id', $membership->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$admin->public_id, 'endMembership'], [$entry->actor_person_id, $entry->operation_id]);
        $ended = $this->announced(HookName::MembershipEnded, $membership->public_id);
        $this->assertSame([['membershipId' => $membership->public_id, 'personId' => $holder->public_id, 'onDay' => $this->fixture->day(0), 'memberThroughAnother' => false]], $ended);

        $own = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $asHolder)->assertStatus(200);
        $own->assertJsonPath('standing', 'ended');
        $this->assertSame(['kind' => 'volunteer'], $own->json('assignment'), 'The holder reads neither reason.');
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $asHolder)->assertStatus(200)->assertJsonPath('standing', 'ended');

        $this->app->make(MembershipAnnouncements::class)->announceChanges();
        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $membership->public_id), 'The daily job does not announce the end again.');
    }

    public function test_a_membership_assigned_today_and_ended_at_once_is_announced_and_assigned_again(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $wrong = $this->assigned($admin, null);
        $holder = $this->holderOf($wrong);

        $this->callOperation('PUT', $this->path($wrong), ['reason' => 'The wrong plan.', 'endsOn' => null], $as)->assertStatus(200)->assertJsonPath('standing', 'ended');
        $again = $this->app->make(Memberships::class)->assign($holder, $this->fixture->plan(), AssignmentKind::Volunteer, 'The right plan.', null, $admin);

        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $wrong->public_id), 'A membership that was pending the day before still announces its end.');
        $this->assertInstanceOf(Membership::class, $again);
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $as)->assertStatus(200)->assertJsonPath('standing', 'good');
    }

    public function test_an_end_on_a_later_day_keeps_the_standing_until_then_and_the_daily_job_announces_it(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, null);

        $this->callOperation('PUT', $this->path($membership), ['reason' => 'Leaves at the end of the month.', 'endsOn' => $this->fixture->day(10)], $as)
            ->assertStatus(200)->assertJsonPath('standing', 'good')->assertJsonPath('endsOn', $this->fixture->day(10));
        $this->assertSame([], $this->announced(HookName::MembershipEnded, $membership->public_id));

        $this->travel(11)->days();
        $this->app->make(MembershipAnnouncements::class)->announceChanges();
        $this->app->make(MembershipAnnouncements::class)->announceChanges();

        $this->assertSame([$this->fixture->day(0)], array_column($this->announced(HookName::MembershipEnded, $membership->public_id), 'onDay'));
        [, $later] = $this->signedIn(self::ADMIN);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $later)->assertStatus(200)->assertJsonPath('standing', 'ended');
    }

    public function test_an_end_moves_earlier_from_yesterday_on_and_never_later(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, $this->fixture->day(30));
        $path = $this->path($membership);

        foreach (['before yesterday' => $this->fixture->day(-2), 'later than its end' => $this->fixture->day(31), 'not a day' => 'soon'] as $case => $day) {
            $this->callOperation('PUT', $path, ['reason' => 'No.', 'endsOn' => $day], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
            $this->assertSame($this->fixture->day(30), $this->endsOn($membership), $case);
        }
        $this->callOperation('PUT', $path, ['reason' => 'Ends sooner.', 'endsOn' => $this->fixture->day(5)], $as)->assertStatus(200);
        $this->callOperation('PUT', $path, ['reason' => 'Later again.', 'endsOn' => $this->fixture->day(6)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->assertSame($this->fixture->day(5), $this->endsOn($membership));

        $this->travel(10)->days();
        [, $later] = $this->signedIn(self::ADMIN);
        $this->callOperation('PUT', $path, ['reason' => 'Ended already.'], $later)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->assertSame($this->fixture->day(-5), $this->endsOn($membership));
    }

    public function test_a_membership_no_admin_assigned_or_one_the_import_source_bills_is_refused_and_unchanged(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $paid = $this->fixture->inGoodStanding();
        $imported = $this->actors->actingAs(self::importActor(), fn (): Membership => $this->accepted($this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource))));

        $this->callOperation('PUT', $this->path($paid), ['reason' => 'No.'], $as)->assertStatus(422)->assertJsonPath('error.code', 'notAssigned');
        $this->callOperation('PUT', $this->path($imported), ['reason' => 'No.'], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertNull($this->endsOn($paid));
        $this->assertNull($this->endsOn($imported));
    }

    public function test_ending_needs_the_permission_a_fresh_proof_a_reason_and_no_undeclared_field_and_another_person_s_is_not_found(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->assigned($admin, null);
        $holder = $this->holderOf($membership);
        [, $asHolder] = $this->signedIn(person: $holder);
        [, $personal] = $this->signedIn(self::ADMIN, TokenScope::PersonalToken);
        $path = $this->path($membership);
        $unknown = '/api/v1/memberships/'.$this->unknownId()->value.'/end';

        $own = $this->callOperation('PUT', $path, ['reason' => 'My own.'], $asHolder)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($this->callOperation('PUT', $unknown, ['reason' => 'My own.'], $asHolder)->getContent(), $own->getContent(), 'A holder learns nothing of which ids exist.');
        $this->callOperation('PUT', $unknown, ['reason' => 'Nothing.'], $as)->assertStatus(404);
        $this->callOperation('PUT', $path, ['reason' => 'Personal.'], $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PUT', $path, [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('PUT', $path, ['reason' => 'Extra.', 'refund' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refund']]]);
        $this->proofs->given = false;
        $this->callOperation('PUT', $path, ['reason' => 'No proof.'], $as)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');

        $this->assertNull($this->endsOn($membership));
        $this->assertSame([], $this->announced(HookName::MembershipEnded, $membership->public_id));
    }

    /**
     * A membership an admin assigned today.
     *
     * @param  Person  $admin  The admin.
     * @param  ?string  $endsOn  Its last day, or null for none.
     */
    private function assigned(Person $admin, ?string $endsOn): Membership
    {
        return $this->accepted($this->app->make(Memberships::class)->assign($this->people->person(), $this->fixture->plan(), AssignmentKind::Volunteer, 'Sample assignment.', $endsOn, $admin));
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
