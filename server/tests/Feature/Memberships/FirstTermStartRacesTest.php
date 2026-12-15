<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Billing\AccountBillingDay;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\PlanService;
use App\Support\Certifications\CertificationDetails;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentFirstTermStart;

/**
 * The listener of a program's completion and the daily job starting one first term at the same moment
 * (docs/design.md MEM-24, API-28): each runs in a process of its own, released together from a gate, so they
 * truly meet; the membership's lock lets one start it and the other find it started, so one correction and one
 * billing day stand.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class FirstTermStartRacesTest extends MembershipsTestCase
{
    public function test_the_listener_and_the_job_starting_one_first_term_together_write_one_correction_and_one_billing_day(): void
    {
        $program = $this->app->make(ProgramFixture::class)->forMembers(stem: 'Sample orientation');
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->create(new CertificationDetails('Sample orientation '.$this->ids->next()->value, '', null, null, 30, 30, [], $program, null)));
        $plan = $this->app->make(PlanService::class)->create(new NewPlan('Sample Plan '.$this->ids->next()->value, new Money(2500, 'USD'), PlanTerm::Monthly, 1, 7 * Plan::SECONDS_A_DAY, false, true, firstTermProgramId: $program->public_id));
        $this->assertInstanceOf(Plan::class, $plan);
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($this->people->person(), $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $memberships->recordPeriod($membership, $this->fixture->day(-61), null, MembershipWriter::Payment));
        $gate = 'test.gate:firstTerm-'.bin2hex(random_bytes(4));

        $answers = $this->runCommands([
            ConcurrentFirstTermStart::command($membership->public_id, $this->fixture->day(-2), MembershipWriter::ProgramCompleted, $gate),
            ConcurrentFirstTermStart::command($membership->public_id, $this->fixture->day(-1), MembershipWriter::LimitReached, $gate),
        ], $gate);

        sort($answers);
        $this->assertSame(['started', 'waitedNot'], $answers);
        $this->assertSame(1, $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->count());
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
    }

    /**
     * Run several processes at once, released together from a gate, and give what each printed.
     *
     * @param  list<string>  $commands  The `php -r` code of each.
     * @param  string  $gate  The session lock they wait at.
     * @return list<string>
     */
    private function runCommands(array $commands, string $gate): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
