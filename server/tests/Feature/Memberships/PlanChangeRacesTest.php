<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Memberships\PlanService;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentPlanChange;

/**
 * Changes of plan sent together (docs/design.md MEM-7, MEM-9): each runs in a process of its own, released
 * together from a gate, so they truly meet on the membership's row. Of two changes asked at once one is
 * written and the other is refused as waiting behind it; a change and a cancel never cross, so a canceled
 * membership is left with no change waiting, whichever came first.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PlanChangeRacesTest extends MembershipsTestCase
{
    public function test_two_changes_asked_at_once_one_is_written_and_the_other_waits_behind_it(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $gate = 'test.gate:planChange-'.bin2hex(random_bytes(4));
        $day = $this->fixture->day(21);

        $responses = $this->runTogether($gate, [
            ConcurrentPlanChange::command(ConcurrentPlanChange::CHANGE, $membership->public_id, $payer->public_id, $this->cheaperPlan()->public_id, $day, $gate),
            ConcurrentPlanChange::command(ConcurrentPlanChange::CHANGE, $membership->public_id, $payer->public_id, $this->cheaperPlan()->public_id, $day, $gate),
        ]);

        sort($responses);
        $this->assertSame(['changed', 'planChangeWaiting'], $responses);
        $this->assertSame(1, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->where('state', PlanChangeState::Scheduled->value)->count());
    }

    public function test_a_change_against_a_cancel_leaves_the_canceled_membership_with_no_change_waiting(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $gate = 'test.gate:planChangeCancel-'.bin2hex(random_bytes(4));

        [$change, $cancel] = $this->runTogether($gate, [
            ConcurrentPlanChange::command(ConcurrentPlanChange::CHANGE, $membership->public_id, $payer->public_id, $this->cheaperPlan()->public_id, $this->fixture->day(21), $gate),
            ConcurrentPlanChange::command(ConcurrentPlanChange::CANCEL, $membership->public_id, $payer->public_id, '', '', $gate),
        ]);

        $this->assertSame('canceled', $cancel);
        $this->assertContains($change, ['changed', 'notRenewing'], 'The change came first and was removed, or came after and was refused.');
        $this->assertNotNull($this->stored(Membership::class)->whereKey($membership->id)->value('canceled_at'));
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->whereIn('state', [PlanChangeState::Pending->value, PlanChangeState::Scheduled->value])->count(), 'No change waits on a canceled membership.');
        $this->assertSame($change === 'changed' ? 1 : 0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->where('state', PlanChangeState::Removed->value)->count());
        DB::table('jobs')->where('payload', 'like', '%'.$membership->public_id.'%')->delete();
    }

    /**
     * A monthly plan of one person sold online, cheaper than the fixture's, so a change to it is a move down.
     */
    private function cheaperPlan(): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Smaller Plan '.bin2hex(random_bytes(4)),
            price: new Money(1500, 'USD'),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands): array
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
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
