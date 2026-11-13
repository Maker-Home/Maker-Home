<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Jobs\Memberships\AnnounceStandingChanges;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Support\Memberships\NewMembership;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\SchedulableJobs;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * The daily job announces what the dates have made true, each change once however often it runs, and
 * decides nothing (docs/design.md MEM-6, section 6.3, MIG-23, MIG-25).
 */
final class AnnounceStandingChangesTest extends MembershipsTestCase
{
    private Memberships $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(Memberships::class);
    }

    public function test_run_twice_it_announces_each_change_once(): void
    {
        $membership = $this->paidFromToday(2, 3);
        $start = CarbonImmutable::now();

        $this->runTheJob();
        $this->runTheJob();
        $this->assertSame([$this->fixture->day(0)], array_column($this->announced(HookName::MembershipStarted, $membership->public_id), 'onDay'));

        $this->travelTo($start->addDays(3));
        $this->runTheJob();
        $this->runTheJob();
        $this->assertCount(1, $this->announced(HookName::MembershipGraceStarted, $membership->public_id));
        $this->assertSame($this->fixture->day(0), $this->announced(HookName::MembershipGraceStarted, $membership->public_id)[0]['onDay']);

        $this->travelTo($start->addDays(6));
        $this->runTheJob();
        $this->runTheJob();
        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $membership->public_id));
        $this->assertCount(1, $this->announced(HookName::MembershipStarted, $membership->public_id));
        $this->assertSame(3, DB::table('membership_announcements')->where('membership_id', $membership->id)->count());
    }

    public function test_a_missed_day_is_made_up_and_a_pause_announces_paused_and_resumed(): void
    {
        $membership = $this->paidFromToday(30, 3);
        $pause = $this->memberships->pause($membership, $this->fixture->day(1), $this->fixture->day(3), 'Away.', null);
        $this->assertInstanceOf(MembershipPause::class, $pause);

        $this->travelTo(CarbonImmutable::now()->addDays(5));
        $this->runTheJob();

        $paused = $this->announced(HookName::MembershipPaused, $membership->public_id);
        $resumed = $this->announced(HookName::MembershipResumed, $membership->public_id);
        $this->assertCount(1, $paused);
        $this->assertCount(1, $resumed);
        $this->assertSame($this->fixture->day(-4), $paused[0]['onDay']);
        $this->assertSame($this->fixture->day(-2), $resumed[0]['onDay']);
        $this->assertCount(1, $this->announced(HookName::MembershipStarted, $membership->public_id));
    }

    public function test_history_before_a_membership_was_made_and_a_membership_billed_elsewhere_are_not_announced(): void
    {
        $old = $this->fixture->lapsed();
        $elsewhere = $this->actors->actingAs(self::importActor(), function (): Membership {
            $membership = $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(1, 1), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(1), MembershipWriter::Import));

            return $membership;
        });

        $this->travelTo(CarbonImmutable::now()->addDays(4));
        $this->runTheJob();

        foreach ([HookName::MembershipStarted, HookName::MembershipGraceStarted, HookName::MembershipLapsed] as $hook) {
            $this->assertSame([], $this->announced($hook, $old->public_id), "{$hook->value} for a lapse before the membership was made");
            $this->assertSame([], $this->announced($hook, $elsewhere->public_id), "{$hook->value} for a membership billed elsewhere");
        }
    }

    public function test_the_job_is_schedulable_and_on_the_daily_schedule(): void
    {
        $this->assertContains(AnnounceStandingChanges::class, $this->app->make(SchedulableJobs::class)->all());
        $names = array_map(static fn (Event $event): ?string => $event->description, $this->app->make(Schedule::class)->events());
        $this->assertContains(AnnounceStandingChanges::key(), $names);
        $this->assertSame([], AnnounceStandingChanges::parameters());
    }

    /**
     * A membership on a new plan, paid from today for some days, made today.
     *
     * @param  int  $through  The last paid day, in days from today.
     * @param  int  $graceDays  The plan's grace period in days.
     */
    private function paidFromToday(int $through, int $graceDays): Membership
    {
        $membership = $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(1, $graceDays)));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * Run the job as the scheduler would.
     */
    private function runTheJob(): void
    {
        $this->app->call([AnnounceStandingChanges::fromArguments(new JobArguments([])), 'handle']);
    }
}
