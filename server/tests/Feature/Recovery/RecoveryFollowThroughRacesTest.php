<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Jobs\Recovery\SendRecoveryCaseReminder;
use App\Models\Recovery\RecoveryHold;
use App\Services\Recovery\RecoveryNotices;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Recovery\ConcurrentRecoveryAct;

/**
 * Two acts on one case of a failed payment at the same moment, each in a process of its own, released
 * together from a gate (docs/design.md PAY-26, P13). Two holds at once leave one hold in force, the later
 * one, and the earlier one released in its place, under the case's lock. A reminder ordered beside a
 * payment of the case sends nothing once the payment is in: the reminder asks, as it is sent, whether its
 * case is still followed up.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RecoveryFollowThroughRacesTest extends RecoveryTestCase
{
    public function test_two_holds_at_once_leave_one_hold_in_force(): void
    {
        $admin = $this->people->person();
        foreach (range(1, 3) as $round) {
            $case = $this->openCase($this->ledgerRows->invoice($this->people->person(), [800], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);

            $outcomes = $this->together([[ConcurrentRecoveryAct::HOLD, $case->public_id, $admin->public_id, 'First reason.'], [ConcurrentRecoveryAct::HOLD, $case->public_id, $admin->public_id, 'Second reason.']]);

            $holds = $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->orderBy('id')->get();
            $this->assertCount(2, $holds, 'Each hold was made, round '.$round.'.');
            $this->assertNotNull($holds->first()?->released_at, 'The earlier one was released in its place, round '.$round.'.');
            $this->assertNull($holds->last()?->released_at, 'The later one is in force, round '.$round.'.');
            sort($outcomes);
            $made = $holds->pluck('public_id')->all();
            sort($made);
            $this->assertSame($made, $outcomes, 'Each answered its own hold, round '.$round.'.');
        }
    }

    public function test_a_reminder_ordered_beside_a_payment_sends_nothing_once_the_case_is_paid(): void
    {
        $admin = $this->people->person();
        foreach (range(1, 3) as $round) {
            $payer = $this->people->person();
            $invoice = $this->ledgerRows->invoice($payer, [800], InvoiceLineType::Donation, forId: $this->unknownId()->value);
            $case = $this->openCase($invoice, null);

            $outcomes = $this->together([[ConcurrentRecoveryAct::REMIND, $case->public_id, $admin->public_id, ''], [ConcurrentRecoveryAct::PAY, $case->public_id, $admin->public_id, $invoice->public_id]]);
            $this->workQueued(SendRecoveryCaseReminder::class);

            $this->assertContains('paid', $outcomes);
            $this->assertTrue(in_array('ordered', $outcomes, true) || in_array('caseNotOpen', $outcomes, true), 'The reminder was ordered or refused, round '.$round.'.');
            $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
            $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer), 'A paid case is reminded of nothing, round '.$round.'.');
        }
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $acts  Each act, its case, its admin and its argument.
     * @return list<string> What each printed.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:recovery-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $caseId, $adminId, $argument]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentRecoveryAct::command($gate, $act, $caseId, $adminId, $argument, self::CURRENCY)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
