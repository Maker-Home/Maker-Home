<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\WorkingTable;
use App\Jobs\Memberships\AnnounceStandingChanges;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\PlanService;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChange;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The daily job announces what the dates have made true, each change once however often it runs and
 * however long it did not, at midnight in the organization's time zone, and decides nothing
 * (docs/design.md MEM-6, section 6.3, MIG-23, MIG-25, R66, R67).
 */
final class AnnounceStandingChangesTest extends MembershipsTestCase
{
    /** A zone behind UTC, whose midnight is the morning in UTC. */
    private const string BEHIND_UTC = 'Pacific/Honolulu';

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

    public function test_a_pause_that_runs_past_the_paid_through_day_resumes_into_grace_and_announces_both(): void
    {
        $membership = $this->paidFromToday(2, 3);
        $pause = $this->memberships->pause($membership, $this->fixture->day(1), $this->fixture->day(5), 'Away.', null);
        $this->assertInstanceOf(MembershipPause::class, $pause);

        $this->travelTo(CarbonImmutable::now()->addDays(6));
        $this->runTheJob();
        $this->runTheJob();

        $this->assertSame([$this->fixture->day(-1)], array_column($this->announced(HookName::MembershipResumed, $membership->public_id), 'onDay'));
        $this->assertSame([$this->fixture->day(-1)], array_column($this->announced(HookName::MembershipGraceStarted, $membership->public_id), 'onDay'), 'The grace that begins on the resumption is announced, once.');
        $this->assertSame([], $this->announced(HookName::MembershipLapsed, $membership->public_id));

        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->runTheJob();
        $this->assertSame([$this->fixture->day(-1)], array_column($this->announced(HookName::MembershipLapsed, $membership->public_id), 'onDay'));
        $this->assertCount(1, $this->announced(HookName::MembershipGraceStarted, $membership->public_id));
    }

    public function test_after_the_upgrade_that_rekeys_claims_kept_under_their_day_the_first_run_announces_nothing_again(): void
    {
        $lapsing = $this->paidFromToday(2, 3);
        $pausing = $this->paidFromToday(30, 3);
        $this->assertInstanceOf(MembershipPause::class, $this->memberships->pause($pausing, $this->fixture->day(1), $this->fixture->day(3), 'Away.', null));
        $this->travelTo(CarbonImmutable::now()->addDays(8));
        $this->runTheJob();
        $ids = [$lapsing->id, $pausing->id];
        $keys = $this->claimKeys($ids);
        $this->assertCount(6, $keys, 'Each membership started; one entered grace and lapsed, the other paused and resumed.');
        $announcedBefore = count($this->hooks->announced);
        // A database installed before claims were keyed by what a change follows from: every claim but a
        // start's is kept under its day, as the migration that brought the new keys left it.
        $unexplained = $this->fixture->day(-1);
        $store = $this->app->make(WorkingStore::class);
        $store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $claims): int => $claims->whereIn('membership_id', $ids)
            ->where('hook', '!=', HookName::MembershipStarted->value)->update(['follows' => DB::raw("'day:' || on_day::text")]));
        $store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $claims): bool => $claims
            ->insert(['membership_id' => $lapsing->id, 'hook' => HookName::MembershipPaused->value, 'follows' => 'day:'.$unexplained, 'on_day' => $unexplained]));

        $migration = require base_path('database/migrations/2026_11_13_004500_rekey_membership_announcement_claims.php');
        DB::transaction(static fn (): mixed => $migration->up());
        $this->runTheJob();

        $this->assertCount($announcedBefore, $this->hooks->announced, 'Nothing announced before the upgrade is announced again.');
        $this->assertSame($keys, array_values(array_filter($this->claimKeys($ids), static fn (string $key): bool => ! str_contains($key, ' day:'))), 'Each old claim has the key the job makes now.');
        $this->assertSame(['day:'.$this->fixture->day(-1)], DB::table('membership_announcements')->where('membership_id', $lapsing->id)->where('follows', 'like', 'day:%')->pluck('follows')->all(), 'A claim the facts do not explain is left as it is.');
        $this->assertSame(0, $this->app->make(MembershipAnnouncements::class)->rekeyOldClaims(), 'Running it again changes nothing.');
    }

    public function test_history_before_a_membership_was_made_and_a_membership_billed_elsewhere_are_not_announced(): void
    {
        $plan = $this->fixture->plan(1, 1);
        $broughtIn = $this->memberships->open(new NewMembership($this->people->person(), $plan));
        $this->assertInstanceOf(Membership::class, $broughtIn);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($broughtIn, $this->fixture->day(-33), $this->fixture->day(-3), MembershipWriter::Payment));
        $elsewhere = $this->actors->actingAs(self::importActor(), function (): Membership {
            $membership = $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(1, 1), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(1), MembershipWriter::Import));

            return $membership;
        });

        $this->runTheJob();
        $this->travelTo(CarbonImmutable::now()->addDays(4));
        $this->runTheJob();

        foreach ([HookName::MembershipStarted, HookName::MembershipGraceStarted, HookName::MembershipLapsed] as $hook) {
            $this->assertSame([], $this->announced($hook, $broughtIn->public_id), "{$hook->value} for a grace and a lapse in the days before the membership was made");
            $this->assertSame([], $this->announced($hook, $elsewhere->public_id), "{$hook->value} for a membership billed elsewhere");
        }
    }

    public function test_the_days_another_system_billed_a_membership_are_not_announced_once_it_is_handed_over(): void
    {
        $membership = $this->actors->actingAs(self::importActor(), function (): Membership {
            $membership = $this->memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(1, 1), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(-20), $this->fixture->day(5), MembershipWriter::Import));

            return $membership;
        });
        $start = CarbonImmutable::now();

        $this->travelTo($start->addDays(10));
        $this->memberships->changeBiller($membership, MembershipBiller::Here);
        $this->runTheJob();
        foreach ([HookName::MembershipStarted, HookName::MembershipGraceStarted, HookName::MembershipLapsed] as $hook) {
            $this->assertSame([], $this->announced($hook, $membership->public_id), "{$hook->value}: it fell while the other system billed it.");
        }
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(0), MembershipWriter::Payment));

        $this->travelTo($start->addDays(13));
        $this->runTheJob();
        $this->assertSame([$this->fixture->day(-2)], array_column($this->announced(HookName::MembershipGraceStarted, $membership->public_id), 'onDay'));
        $this->assertSame([$this->fixture->day(-1)], array_column($this->announced(HookName::MembershipLapsed, $membership->public_id), 'onDay'));
    }

    public function test_a_run_after_more_than_a_week_without_one_announces_every_change_of_those_days(): void
    {
        $membership = $this->paidFromToday(2, 3);

        $this->travelTo(CarbonImmutable::now()->addDays(20));
        $this->runTheJob();

        $this->assertSame([$this->fixture->day(-20)], array_column($this->announced(HookName::MembershipStarted, $membership->public_id), 'onDay'));
        $this->assertSame([$this->fixture->day(-17)], array_column($this->announced(HookName::MembershipGraceStarted, $membership->public_id), 'onDay'));
        $this->assertSame([$this->fixture->day(-14)], array_column($this->announced(HookName::MembershipLapsed, $membership->public_id), 'onDay'));
    }

    public function test_one_membership_that_cannot_be_announced_is_logged_and_the_rest_are_announced(): void
    {
        $broken = $this->paidFromToday(1, 0);
        $after = $this->paidFromToday(1, 0);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->instance(HookAnnouncer::class, new BrokenForOneAnnouncer($this->hooks, $broken->public_id));
        $this->app->forgetInstance(MembershipAnnouncements::class);

        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->runTheJob();

        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $after->public_id), 'A membership after the broken one is announced.');
        $this->assertSame([], $this->announced(HookName::MembershipLapsed, $broken->public_id));
        $this->assertSame(0, DB::table('membership_announcements')->where('membership_id', $broken->id)->count(), 'Nothing is claimed for it, so the next run tries it again.');
        $this->assertTrue($log->has('error', 'A membership\'s changes of standing could not be announced'));

        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $this->app->forgetInstance(MembershipAnnouncements::class);
        $this->runTheJob();
        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $broken->public_id));
    }

    public function test_a_grace_period_changed_after_a_lapse_was_announced_announces_it_neither_again_nor_never(): void
    {
        $plans = $this->app->make(PlanService::class);
        $lengthened = $this->paidFromToday(0, 2);
        $shortened = $this->paidFromToday(0, 10);
        $start = CarbonImmutable::now();

        $this->travelTo($start->addDays(4));
        $this->runTheJob();
        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $lengthened->public_id));
        $this->assertInstanceOf(Plan::class, $plans->change($this->planOf($lengthened), new PlanChange(gracePeriodSeconds: 5 * Plan::SECONDS_A_DAY)));
        $this->assertInstanceOf(Plan::class, $plans->change($this->planOf($shortened), new PlanChange(gracePeriodSeconds: Plan::SECONDS_A_DAY)));
        $this->runTheJob();

        $this->travelTo($start->addDays(8));
        $this->runTheJob();
        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $lengthened->public_id), 'Its lapse follows the same paid-through day, so it is not announced again.');
        $this->assertSame([$this->fixture->day(-4)], array_column($this->announced(HookName::MembershipLapsed, $shortened->public_id), 'onDay'), 'The shorter grace lapses it the day it applies, and that is announced.');
    }

    public function test_a_membership_that_reaches_its_end_announces_it_once(): void
    {
        $admin = $this->people->person();
        $membership = $this->memberships->assign($this->people->person(), $this->fixture->plan(), AssignmentKind::Sponsored, 'For a season.', $this->fixture->day(2), $admin);
        $this->assertInstanceOf(Membership::class, $membership);

        $this->travelTo(CarbonImmutable::now()->addDays(5));
        $this->runTheJob();
        $this->runTheJob();

        $this->assertSame([$this->fixture->day(-2)], array_column($this->announced(HookName::MembershipEnded, $membership->public_id), 'onDay'));
        $this->assertSame([], $this->announced(HookName::MembershipGraceStarted, $membership->public_id));
    }

    public function test_a_hook_says_whether_the_holder_is_still_a_member_through_another_membership(): void
    {
        $holder = $this->people->person();
        $alone = $this->paidFromToday(1, 0);
        $lapsing = $this->memberships->open(new NewMembership($holder, $this->fixture->plan(1, 0)));
        $this->assertInstanceOf(Membership::class, $lapsing);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($lapsing, $this->fixture->day(0), $this->fixture->day(1), MembershipWriter::Payment));
        $this->assertInstanceOf(Membership::class, $this->memberships->assign($holder, $this->fixture->plan(), AssignmentKind::Volunteer, 'Helps every week.', null, $this->people->person()));

        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->runTheJob();

        $this->assertSame([true], array_column($this->announced(HookName::MembershipLapsed, $lapsing->public_id), 'memberThroughAnother'));
        $this->assertSame([false], array_column($this->announced(HookName::MembershipLapsed, $alone->public_id), 'memberThroughAnother'));
    }

    public function test_the_job_is_schedulable_and_runs_at_midnight_in_the_organizations_time_zone(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::BEHIND_UTC);
        $this->app->forgetInstance(ScheduledJobEvents::class);
        $this->app->forgetInstance(Schedule::class);

        $this->assertContains(AnnounceStandingChanges::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AnnounceStandingChanges::key()));
        $this->assertCount(1, $events);
        $zone = $events[0]->timezone;
        $this->assertSame(['0 0 * * *', self::BEHIND_UTC], [$events[0]->expression, $zone instanceof \DateTimeZone ? $zone->getName() : $zone]);
        $this->assertSame([], AnnounceStandingChanges::parameters());
    }

    public function test_in_a_zone_behind_utc_a_change_is_announced_on_the_organizations_day_not_the_utc_one(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::BEHIND_UTC);
        $membership = $this->paidFromToday(0, 0);
        $today = $this->fixture->day(0);

        $this->travelTo(CarbonImmutable::parse($today.' 20:00', self::BEHIND_UTC));
        $this->assertNotSame($today, CarbonImmutable::now('UTC')->format('Y-m-d'), 'It is already the next day in UTC.');
        $this->runTheJob();
        $this->assertSame([], $this->announced(HookName::MembershipLapsed, $membership->public_id));

        $this->travelTo(CarbonImmutable::parse($today.' 00:00:30', self::BEHIND_UTC)->addDay());
        $this->runTheJob();
        $this->assertSame([MembershipFacts::addDays($today, 1)], array_column($this->announced(HookName::MembershipLapsed, $membership->public_id), 'onDay'));
    }

    /**
     * Every claim of some memberships, as `<membership> <hook> <key>`, in order.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     * @return list<string>
     */
    private function claimKeys(array $membershipKeys): array
    {
        $keys = [];
        foreach (DB::table('membership_announcements')->whereIn('membership_id', $membershipKeys)->orderBy('membership_id')->orderBy('hook')->orderBy('follows')->get(['membership_id', 'hook', 'follows']) as $claim) {
            $keys[] = $claim->membership_id.' '.$claim->hook.' '.$claim->follows;
        }

        return $keys;
    }

    /**
     * The plan of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function planOf(Membership $membership): Plan
    {
        return $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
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
