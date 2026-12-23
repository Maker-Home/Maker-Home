<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Memberships\PlanChangeState;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Services\Memberships\MembershipDays;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditPathViolation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * Every built-in job runs as the built-in schedule runs it, with nobody acting, so a job that writes a record acts as
 * the system itself, and the jobs are found from the schedule itself, so a job added later is covered with no line
 * added here (OPS-12, AUD-1).
 *
 * The sample set is loaded, with a scheduled change of a plan due today beside it, and the clock is moved to each
 * moment at which a built-in job is next due, counted from now and from a month, two months and a year on, so the
 * samples' later days are reached. The tests marked slow are out of the default run: `mh test phpunit integration
 * --group slow`. It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs for a
 * change that adds an operation, a kit component or a permission, and the nightly runs.
 */
#[Group('rules')]
final class BuiltInJobsActWithNobodyActingTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** The days after now that the moments are counted from. */
    private const array STARTS = [0, 31, 62, 370];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5c::1']);
        $this->app->make(StoredSettings::class)->refresh();
    }

    #[Group('slow')]
    public function test_every_built_in_job_runs_in_the_tick_with_nobody_acting_and_leaves_nobody_acting(): void
    {
        Http::preventStrayRequests();
        $actors = $this->app->make(ActorContext::class);
        [$loaded, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $loaded, $output);
        $this->aPlanChangeDueToday();
        $jobs = $this->builtInJobs();
        $this->assertNotEmpty($jobs);
        $this->assertNull($actors->current(), 'The tick starts with nobody acting.');

        /** @var array<string, true> $ran */
        $ran = [];
        /** @var array<string, string> $faults */
        $faults = [];
        /** @var array<string, true> $leftActing */
        $leftActing = [];
        Events::listen(ScheduledTaskStarting::class, static function (ScheduledTaskStarting $starting) use ($jobs, &$ran): void {
            $key = BuiltInSchedule::keyOf($starting->task);
            if (isset($jobs[$key])) {
                $ran[$key] = true;
            }
        });
        Events::listen(ScheduledTaskFinished::class, static function (ScheduledTaskFinished $finished) use ($jobs, $actors, &$leftActing): void {
            $key = BuiltInSchedule::keyOf($finished->task);
            if (isset($jobs[$key]) && self::someoneActs($actors)) {
                $leftActing[$key] = true;
                $actors->forget();
            }
        });
        Events::listen(ScheduledTaskFailed::class, static function (ScheduledTaskFailed $failed) use ($jobs, $actors, &$faults, &$leftActing): void {
            $key = BuiltInSchedule::keyOf($failed->task);
            if (! isset($jobs[$key])) {
                return;
            }
            if ($failed->exception instanceof AuditPathViolation) {
                $faults[$key] = $failed->exception->getMessage();
            }
            if (self::someoneActs($actors)) {
                $leftActing[$key] = true;
                $actors->forget();
            }
        });

        $now = CarbonImmutable::now();
        foreach (self::STARTS as $days) {
            foreach ($this->momentsDue($jobs, $now->addDays($days)) as $moment) {
                $this->travelTo($moment);
                [$ticked, $tick] = $this->runCommand('schedule:run');
                $this->assertSame(0, $ticked, $tick);
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($jobs), array_keys($ran))), 'Every built-in job ran in a tick.');
        $this->assertSame([], $faults, 'No built-in job fails for want of somebody acting.');
        $this->assertSame([], array_keys($leftActing), 'No built-in job leaves somebody acting behind it.');
    }

    /**
     * Whether somebody is acting now, read afresh after a job ran.
     *
     * @param  ActorContext  $actors  Who is acting.
     */
    private static function someoneActs(ActorContext $actors): bool
    {
        return $actors->current() !== null;
    }

    /**
     * The built-in jobs, as the schedule holds them: every event but a row's, by key.
     *
     * @return array<string, Event>
     */
    private function builtInJobs(): array
    {
        $rows = $this->app->make(ScheduledJobEvents::class);
        $jobs = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($rows->rowOf($event) === null) {
                $jobs[BuiltInSchedule::keyOf($event)] = $event;
            }
        }

        return $jobs;
    }

    /**
     * The moments, in order, at which each job is next due after a moment.
     *
     * @param  array<string, Event>  $jobs  The jobs.
     * @param  CarbonImmutable  $after  The moment.
     * @return list<CarbonImmutable>
     */
    private function momentsDue(array $jobs, CarbonImmutable $after): array
    {
        $moments = [];
        foreach ($jobs as $event) {
            $due = CarbonImmutable::instance($event->nextRunDate($after))->utc();
            $moments[$due->getTimestamp()] = $due;
        }
        ksort($moments);

        return array_values($moments);
    }

    /**
     * A scheduled change of a sample membership's plan, to take effect today, for the job that applies
     * them.
     */
    private function aPlanChangeDueToday(): void
    {
        $membership = (new Membership)->newQuery()->orderBy('id')->firstOrFail();
        $to = (new Plan)->newQuery()->whereKeyNot($membership->plan_id)->orderBy('id')->firstOrFail();
        $today = $this->app->make(MembershipDays::class)->today();
        $this->asSystem(static fn (): bool => DB::transaction(static fn (): bool => new MembershipPlanChange([
            'membership_id' => $membership->id,
            'from_plan_id' => $membership->plan_id,
            'to_plan_id' => $to->id,
            'state' => PlanChangeState::Scheduled,
            'effective_on' => $today,
            'requested_by_person_id' => $membership->payer_person_id,
        ])->save()));
    }

    /**
     * Do some work as the system, as the samples are loaded.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
