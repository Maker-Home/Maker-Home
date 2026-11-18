<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InstructorPay\ConcurrentApproval;
use Tests\Support\InstructorPay\ConcurrentEarningChange;

/**
 * Approvals of what an instructor earned sent together (docs/design.md INS-5): each in a process of its
 * own, released together from a gate. Of two approvals at once of one line, the line's lock lets one
 * write the approval and the other find it there, so it is approved once. Of two figures set at once, and
 * of two jobs at once after a refund, the class's lock lets one write its line and the other find the
 * total already right. Of a figure set and a job at once after a refund, the refund is in the figure
 * whichever runs first, and no line of nothing waits. Of an approval of a waiting line of nothing and a
 * figure set at once, both take the class's lock first, so neither fails and the line is approved once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class InstructorEarningRacesTest extends EarningsTestCase
{
    /** How many times an approval and a set are run together. */
    private const int ROUNDS = 8;

    public function test_two_approvals_at_once_approve_a_line_once(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($event, $teacher);
        $line = $this->earningsOf($event)[$teacher->id][0];
        [$treasurer] = $this->treasurer();
        $gate = 'test.gate:approval-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [ConcurrentApproval::command($line->public_id, $treasurer->public_id, $gate), ConcurrentApproval::command($line->public_id, $treasurer->public_id, $gate)]);

        $this->assertSame(['approved', 'approved'], $answers);
        $this->assertSame(1, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->count(), 'Approved once.');
    }

    public function test_two_figures_set_at_once_for_one_instructor_write_one_correction(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($event, $teacher);
        $line = $this->earningsOf($event)[$teacher->id][0];
        [$treasurer] = $this->treasurer();
        $gate = 'test.gate:set-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [ConcurrentEarningChange::setting($line->public_id, $treasurer->public_id, 1000, $gate), ConcurrentEarningChange::setting($line->public_id, $treasurer->public_id, 1000, $gate)]);

        $this->assertSame(['done', 'done'], $answers);
        $this->assertSame([$teacher->id => 1000], $this->totalsOf($event));
        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertSame([5000, -4000, 0], array_map(static fn (InstructorEarning $line): int => $line->amount, $lines), 'The class\'s lock lets one write the difference and the other find the total set, kept as its own line of nothing.');
    }

    public function test_two_jobs_at_once_after_a_refund_add_one_correction(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($event);
        $this->submitLast($event, $teacher);
        $this->refund($this->paymentOf($seat), 1000);
        $gate = 'test.gate:jobs-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [ConcurrentEarningChange::workingOut($event->public_id, $gate), ConcurrentEarningChange::workingOut($event->public_id, $gate)]);

        $this->assertSame(['done', 'done'], $answers);
        $this->assertSame([$teacher->id => 1500], $this->totalsOf($event));
        $this->assertCount(2, $this->earningsOf($event)[$teacher->id], 'One correction.');
    }

    public function test_a_figure_set_and_a_job_at_once_after_a_refund_leave_the_figure_and_nothing_waiting(): void
    {
        [$event, $teacher, $seat] = $this->feeClass();
        $this->workEarnings();
        $this->refund($this->paymentOf($seat), 1000);
        $line = $this->earningsOf($event)[$teacher->id][0];
        [$treasurer] = $this->treasurer();
        $gate = 'test.gate:set-and-job-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [ConcurrentEarningChange::setting($line->public_id, $treasurer->public_id, 1500, $gate), ConcurrentEarningChange::workingOut($event->public_id, $gate)]);

        $this->assertSame(['done', 'done'], $answers);
        $this->assertSame([$teacher->id => 1500], $this->totalsOf($event));
        $nothing = array_values(array_map(static fn (InstructorEarning $line): int => $line->id, array_filter($this->earningsOf($event)[$teacher->id], static fn (InstructorEarning $line): bool => $line->amount === 0 && $line->made_by_person_id === null)));
        $this->assertSame(count($nothing), $this->stored(InstructorEarningApproval::class)->whereIn('instructor_earning_id', $nothing)->count(), 'No line of nothing waits to say the refund came after.');
    }

    public function test_an_approval_and_a_set_at_once_never_answer_a_failure_and_approve_nothing_twice(): void
    {
        [$event, $teacher, $seat] = $this->feeClass();
        $this->workEarnings();
        [$treasurer, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$teacher->id][0], 0, $as)->assertStatus(201);

        foreach (range(1, self::ROUNDS) as $round) {
            $this->refund($this->paymentOf($seat), 100);
            $this->workEarnings();
            $lines = $this->earningsOf($event)[$teacher->id];
            $waiting = $lines[count($lines) - 1];
            $this->assertSame([0, null], [$waiting->amount, $waiting->made_by_person_id], 'A line of nothing waits.');
            $gate = 'test.gate:approve-and-set-'.bin2hex(random_bytes(4));

            $answers = $this->runTogether($gate, [ConcurrentApproval::command($waiting->public_id, $treasurer->public_id, $gate), ConcurrentEarningChange::setting($waiting->public_id, $treasurer->public_id, $round * 10, $gate)]);

            $this->assertSame(['approved', 'done'], $answers, "Neither fails, round {$round}.");
            $this->assertSame(1, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $waiting->id)->count(), "Approved once, round {$round}.");
            $this->assertSame([$teacher->id => $round * 10], $this->totalsOf($event), "The figure set stands, round {$round}.");
        }
        $ids = array_map(static fn (InstructorEarning $line): int => $line->id, $this->earningsOf($event)[$teacher->id]);
        $this->assertSame(count($ids), $this->stored(InstructorEarningApproval::class)->whereIn('instructor_earning_id', $ids)->count(), 'Every line approved, and each once.');
    }

    /**
     * Start each command, wait until each is ready at the gate, open the gate, and read each answer.
     *
     * @param  string  $gate  The session lock the processes wait at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed, in the order started.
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
