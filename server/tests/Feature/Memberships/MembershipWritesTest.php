<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Memberships are written through one service, audited, and while the system being left bills one its
 * dates are written only by the import, judged on the row as stored when the write is made (docs/design.md
 * MEM-2, MEM-8, MEM-11, MIG-14, MIG-25, R66).
 */
final class MembershipWritesTest extends MembershipsTestCase
{
    private Memberships $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(Memberships::class);
    }

    public function test_the_guard_refuses_every_other_writer_of_a_membership_billed_elsewhere_and_writes_nothing(): void
    {
        $membership = $this->billedElsewhere();
        $pause = $this->actors->actingAs(self::importActor(), fn (): MembershipPause|Refusal => $this->memberships->pause($membership, $this->fixture->day(40), null, 'Brought in.', null, MembershipWriter::Import));
        $this->assertInstanceOf(MembershipPause::class, $pause);
        $periods = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count();
        $pauses = $this->stored(MembershipPause::class)->where('membership_id', $membership->id)->count();

        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(30), MembershipWriter::Payment));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->pause($membership, $this->fixture->day(1), null, 'Asked here.', $this->people->person()));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->resume($pause, $this->fixture->day(45)));

        $this->assertSame($periods, $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count());
        $this->assertSame($pauses, $this->stored(MembershipPause::class)->where('membership_id', $membership->id)->count());
        $this->assertNull($this->stored(MembershipPause::class)->whereKey($pause->id)->firstOrFail()->resumes_on);
    }

    public function test_only_the_import_writes_a_membership_billed_elsewhere_and_an_import_run_writes_as_the_import_whatever_it_names(): void
    {
        $membership = $this->billedElsewhere();

        $imported = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(31), $this->fixture->day(60), MembershipWriter::Import));
        $namedPayment = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(61), $this->fixture->day(90), MembershipWriter::Payment));

        $this->assertInstanceOf(MembershipPeriod::class, $imported);
        $this->assertSame(PeriodSource::Import, $imported->recorded_by);
        $this->assertInstanceOf(MembershipPeriod::class, $namedPayment);
        $this->assertSame(PeriodSource::Import, $namedPayment->recorded_by, 'An import run writes as the import whatever writer it names.');
        $periods = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count();
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->recordPeriod($membership, $this->fixture->day(91), null, MembershipWriter::Assignment));
        $this->assertSame($periods, $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count());
    }

    public function test_an_import_run_naming_another_writer_is_refused_on_a_membership_this_system_bills(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $periods = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count();

        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Payment)));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->actors->actingAs(self::importActor(), fn (): MembershipPause|Refusal => $this->memberships->pause($membership, $this->fixture->day(3), null, 'Named a pause.', null, MembershipWriter::Pause)));
        $this->assertSame($periods, $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->count());
        $this->assertSame(0, $this->stored(MembershipPause::class)->where('membership_id', $membership->id)->count());
    }

    public function test_the_guard_judges_who_bills_the_membership_as_stored_when_the_write_is_made_not_as_the_model_was_loaded(): void
    {
        $handedHere = $this->billedElsewhere();
        $this->travel(3)->days();
        $this->memberships->changeBiller($this->stored(Membership::class)->whereKey($handedHere->id)->firstOrFail(), MembershipBiller::Here);
        $this->assertTrue($handedHere->isInChargeElsewhere(), 'The model loaded before the hand-over still says the import source bills it.');

        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($handedHere, $this->fixture->day(31), $this->fixture->day(60), MembershipWriter::Import)));
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($handedHere, $this->fixture->day(31), $this->fixture->day(60), MembershipWriter::Payment));
        $stored = $this->stored(Membership::class)->whereKey($handedHere->id)->firstOrFail();
        $this->assertSame([MembershipBiller::Here, $this->fixture->day(0)], [$stored->billed_by, $stored->biller_since], 'The day this system took charge is kept.');

        $handedAway = $this->fixture->inGoodStanding();
        $pause = $this->memberships->pause($handedAway, $this->fixture->day(5), null, 'Away.', null);
        $this->assertInstanceOf(MembershipPause::class, $pause);
        $this->memberships->changeBiller($this->stored(Membership::class)->whereKey($handedAway->id)->firstOrFail(), MembershipBiller::ImportSource);
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->recordPeriod($handedAway, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Payment));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->pause($handedAway, $this->fixture->day(30), null, 'Again.', null));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->resume($pause, $this->fixture->day(9)));
        $this->assertNull($this->stored(MembershipPause::class)->whereKey($pause->id)->firstOrFail()->resumes_on);
    }

    public function test_handing_a_membership_to_the_biller_it_has_changes_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $since = $membership->biller_since;
        $entries = $this->auditEntries();
        $this->travel(2)->days();

        $this->memberships->changeBiller($membership, MembershipBiller::Here);

        $this->assertSame($since, $this->stored(Membership::class)->whereKey($membership->id)->firstOrFail()->biller_since);
        $this->assertSame($entries, $this->auditEntries());
    }

    public function test_a_pause_is_refused_on_a_plan_that_does_not_allow_one_and_a_pause_the_import_brings_is_not(): void
    {
        $plan = $this->fixture->plan(allowsPause: false);
        $membership = $this->fixture->inGoodStanding($plan);

        $this->assertRefused(RefusalCode::PauseNotAllowed, $this->memberships->pause($membership, $this->fixture->day(2), null, 'Away.', $this->people->person()));
        $this->assertSame(0, $this->stored(MembershipPause::class)->where('membership_id', $membership->id)->count());

        $holder = $this->people->person();
        $brought = $this->actors->actingAs(self::importActor(), function () use ($holder, $plan): MembershipPause|Refusal {
            $imported = $this->memberships->open(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $imported);

            return $this->memberships->pause($imported, $this->fixture->day(2), null, 'Paused there.', null, MembershipWriter::Import);
        });
        $this->assertInstanceOf(MembershipPause::class, $brought);
    }

    public function test_the_import_never_writes_a_membership_this_system_bills_and_no_other_writer_can_claim_to_be_it(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $refused = $this->actors->actingAs(self::importActor(), fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Import));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $refused);
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->actors->actingAs(self::importActor(), fn (): Membership|Refusal => $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan()))));
        $this->assertRefused(RefusalCode::InChargeElsewhere, $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource)));

        $this->expectException(\LogicException::class);
        $this->memberships->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Import);
    }

    public function test_an_assignment_starts_today_without_charge_is_audited_and_announces_its_start_once(): void
    {
        $admin = $this->people->person();
        $holder = $this->people->person();
        $plan = $this->fixture->plan();

        $membership = $this->memberships->assign($holder, $plan, AssignmentKind::Scholarship, 'A scholarship for the term.', $this->fixture->day(90), $admin);

        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertSame(MembershipBiller::Here, $membership->billed_by);
        $this->assertSame(AssignmentKind::Scholarship, $membership->assignment_kind);
        $this->assertSame($admin->id, $membership->assigned_by_person_id);
        $this->assertSame($this->fixture->day(90), $membership->ends_on);
        $period = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$this->fixture->day(0), $this->fixture->day(90), PeriodSource::Assignment], [$period->starts_on, $period->paid_through, $period->recorded_by]);
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'membership')->where('record_public_id', $membership->public_id)->where('action', 'created')->count());
        $this->assertCount(1, $this->announced(HookName::MembershipStarted, $membership->public_id));
        $this->assertSame(1, DB::table('membership_announcements')->where('membership_id', $membership->id)->count());
    }

    public function test_an_assignment_ending_before_today_is_refused_and_one_on_a_family_plan_covers_the_household(): void
    {
        $admin = $this->people->person();
        $this->assertRefused(RefusalCode::Malformed, $this->memberships->assign($this->people->person(), $this->fixture->plan(), AssignmentKind::Volunteer, 'Late.', $this->fixture->day(-1), $admin));

        ['household' => $household, 'adult' => $adult] = $this->people->household();
        $family = $this->memberships->assign($adult, $this->fixture->plan(4), AssignmentKind::Sponsored, 'Sponsored family.', null, $admin);
        $this->assertInstanceOf(Membership::class, $family);
        $this->assertSame($household->id, $family->household_id);
        $single = $this->memberships->assign($adult, $this->fixture->plan(), AssignmentKind::Sponsored, 'Just them.', null, $admin);
        $this->assertInstanceOf(Membership::class, $single);
        $this->assertNull($single->household_id);
    }

    public function test_an_assignment_on_a_family_plan_smaller_than_the_household_is_refused_naming_both_counts(): void
    {
        $admin = $this->people->person();
        ['adult' => $adult] = $this->people->household();
        $before = $this->stored(Membership::class)->count();

        $refused = $this->memberships->assign($adult, $this->fixture->plan(2), AssignmentKind::Sponsored, 'Too many.', null, $admin);

        $this->assertRefused(RefusalCode::StillDependedOn, $refused);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('covers 2 and the household holds 3', $refused->message);
        $this->assertSame($before, $this->stored(Membership::class)->count());
    }

    public function test_a_household_is_covered_only_by_a_family_plan_large_enough_that_its_holder_is_in(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->people->household();

        $this->assertRefused(RefusalCode::StillDependedOn, $this->memberships->open(new NewMembership($payer, $this->fixture->plan(), household: $household)));
        $this->assertRefused(RefusalCode::StillDependedOn, $this->memberships->open(new NewMembership($payer, $this->fixture->plan(2), household: $household)));
        $this->assertRefused(RefusalCode::StillDependedOn, $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(4), household: $household)));
        $covering = $this->memberships->open(new NewMembership($payer, $this->fixture->plan(3), household: $household));
        $this->assertInstanceOf(Membership::class, $covering);
        $this->assertSame($payer->id, $covering->payer_person_id);
    }

    public function test_spans_and_pauses_out_of_order_are_refused(): void
    {
        $membership = $this->fixture->inGoodStanding();

        $this->assertRefused(RefusalCode::Malformed, $this->memberships->recordPeriod($membership, $this->fixture->day(5), $this->fixture->day(4), MembershipWriter::Payment));
        $this->assertRefused(RefusalCode::Malformed, $this->memberships->pause($membership, $this->fixture->day(5), $this->fixture->day(5), 'None.', null));
        $pause = $this->memberships->pause($membership, $this->fixture->day(5), null, 'Away.', null);
        $this->assertInstanceOf(MembershipPause::class, $pause);
        $this->assertRefused(RefusalCode::Malformed, $this->memberships->resume($pause, $this->fixture->day(4)));
    }

    /**
     * A membership the import source bills, opened and paid by the import.
     */
    private function billedElsewhere(): Membership
    {
        $holder = $this->people->person();
        $plan = $this->fixture->plan();

        return $this->actors->actingAs(self::importActor(), function () use ($holder, $plan): Membership {
            $membership = $this->memberships->open(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(30), MembershipWriter::Import));
            $this->assertTrue($membership->isInChargeElsewhere());

            return $membership;
        });
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  object|true  $answer  The answer.
     */
    private function assertRefused(RefusalCode $code, object|true $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
