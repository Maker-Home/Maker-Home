<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Billing\AccountBillingDay;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Support\Billing\BillingDay;
use App\Support\Billing\BillingRun;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\BillingSwitch\ConcurrentSwitch;

/**
 * A switch beside another write of the same payer or membership (docs/design.md MIG-14, PAY-16, PAY-33),
 * each other write in this process and each switch in a process of its own. A billing run of the payer
 * holds their billing lock: a hand-back waits for it and then sees the run's invoice, unpaid, and is
 * refused; a switch to here waits for it, and the membership's first term here is billed by the next run,
 * never by the one under way. The billing lock alone, held past the wait, answers unavailable. Two switches
 * of one membership at once make one switch, and the other answers it as it now stands. A switch while an
 * import writes a span waits for it, and counts the billing day from the span written.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class BillerSwitchRacesTest extends BillingSwitchTestCase
{
    /** How long the test waits for the other process to be seen waiting, in seconds. */
    private const int WAIT_SECONDS = 30;

    public function test_a_hand_back_while_a_billing_run_of_the_payer_holds_the_lock_waits_and_then_sees_the_runs_invoice(): void
    {
        $this->freezeTime();
        $today = $this->today();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->sourceNowSays($membership, MembershipTermDays::after($today, 400), false);
        $this->refresh($payer);

        DB::beginTransaction();
        try {
            $this->bill($payer, $today);
            $this->assertCount(1, $this->renewals($payer), 'The run raised the term\'s invoice, not yet committed.');
            $other = $this->start(ConcurrentSwitch::command($membership->public_id, MembershipBiller::ImportSource, 'Asked to go back for now.', self::CURRENCY, $this->folders->root));
            $this->assertTrue($this->seenWaiting($other['pid']), 'The hand-back waits for the run.');
        } finally {
            DB::commit();
        }

        $this->assertSame('invalidArgument You can\'t hand this membership back while its invoice here is unpaid.', $this->answerOf($other));
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_a_switch_to_here_while_a_billing_run_of_the_payer_holds_the_lock_waits_and_is_billed_by_the_next_run(): void
    {
        $this->freezeTime();
        $today = $this->today();
        $payer = $this->payer();
        $billedHere = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        DB::beginTransaction();
        try {
            $run = $this->bill($payer, $today);
            $this->assertInstanceOf(BillingRun::class, $run);
            $other = $this->start(ConcurrentSwitch::command($membership->public_id, MembershipBiller::Here, '', self::CURRENCY, $this->folders->root));
            $this->assertTrue($this->seenWaiting($other['pid']), 'The switch waits for the run.');
        } finally {
            DB::commit();
        }

        $this->assertSame('here', $this->answerOf($other));
        $this->assertSame([$billedHere->public_id], $this->membershipsOn($run->invoice->id), 'The run under way billed only what was billed here when it began.');
        $next = $this->bill($payer, MembershipTermDays::after($today, 1));
        $this->assertInstanceOf(BillingRun::class, $next);
        $this->assertSame([$membership->public_id], $this->membershipsOn($next->invoice->id));
        $this->assertSame($today, $this->stored(InvoiceLine::class)->where('invoice_id', $next->invoice->id)->sole()->term_starts_on, 'Its first term here starts the day after the source\'s paid-through day.');
    }

    public function test_the_billing_lock_held_past_the_wait_answers_unavailable(): void
    {
        $this->freezeTime();
        $today = $this->today();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $holder = $this->connection();
        $holder->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([BillingSchedule::LOCK.$payer->id]);
        try {
            $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', 'You can\'t switch this membership while it is being billed. Try again in a minute.');
        } finally {
            $holder->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([BillingSchedule::LOCK.$payer->id]);
        }

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
    }

    public function test_two_switches_of_one_membership_at_once_make_one_switch(): void
    {
        $this->freezeTime();
        $today = $this->today();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $gate = 'test.gate:billerSwitch-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $both = [];
        for ($n = 0; $n < 2; $n++) {
            $both[] = $this->start(ConcurrentSwitch::command($membership->public_id, MembershipBiller::Here, '', self::CURRENCY, $this->folders->root, $gate));
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);

        $this->assertSame(['here', 'here'], array_map($this->answerOf(...), $both), 'Each answers the membership as it now stands.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count(), 'One billing day.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $membership->public_id)->whereRaw('changes::text like ?', ['%"here"%'])->count(), 'One change of biller.');
    }

    public function test_a_switch_while_an_import_writes_a_span_waits_and_counts_the_day_from_that_span(): void
    {
        $this->freezeTime();
        $today = $this->today();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        DB::beginTransaction();
        try {
            $this->assertInstanceOf(MembershipPeriod::class, $this->asImport(fn (): mixed => $this->app->make(MembershipRepository::class)->recordPeriod($membership, $today, MembershipTermDays::after($today, 29), MembershipWriter::Import)));
            $other = $this->start(ConcurrentSwitch::command($membership->public_id, MembershipBiller::Here, '', self::CURRENCY, $this->folders->root));
            $this->assertTrue($this->seenWaiting($other['pid']), 'The switch waits for the import.');
        } finally {
            DB::commit();
        }

        $this->assertSame('here', $this->answerOf($other));
        $this->assertSame(MembershipTermDays::after($today, 30), $this->app->make(MembershipDueItems::class)->nextRenewalOf($this->reread($membership)), 'It is first billed here the day after the span the import wrote.');
        $this->assertTrue((new BillingDay($this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->sole()->counted_from))->isOn(MembershipTermDays::after($today, 30)), 'And its billing day falls on that day.');
    }

    /**
     * Start a process of the switch and read that it is ready.
     *
     * @param  string  $command  Its `php -r` code.
     * @return array{process: resource, out: resource, errors: resource, pid: int}
     */
    private function start(string $command): array
    {
        $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $ready = (string) fgets($pipes[1]);
        $this->assertStringStartsWith('ready ', $ready, 'The other process did not get ready.');

        return ['process' => $process, 'out' => $pipes[1], 'errors' => $pipes[2], 'pid' => (int) substr(trim($ready), 6)];
    }

    /**
     * What a process of the switch printed once it ended, holding it to having ended well.
     *
     * @param  array{process: resource, out: resource, errors: resource, pid: int}  $started  The process.
     */
    private function answerOf(array $started): string
    {
        $answer = (string) stream_get_contents($started['out']);
        $errors = (string) stream_get_contents($started['errors']);
        fclose($started['out']);
        fclose($started['errors']);
        $this->assertSame(0, proc_close($started['process']), "The other process failed: {$answer} {$errors}");
        $this->assertSame('', $errors);

        return $answer;
    }

    /**
     * The memberships whose terms an invoice bills, by their ids.
     *
     * @param  int  $invoiceKey  The invoice's row key.
     * @return list<string>
     */
    private function membershipsOn(int $invoiceKey): array
    {
        return array_values(array_map(strval(...), $this->stored(InvoiceLine::class)->where('invoice_id', $invoiceKey)->where('type', InvoiceLineType::MembershipTerm->value)->orderBy('id')->pluck('for_record')->all()));
    }

    /**
     * A connection of the test's own to its database, beside the application's.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Whether a database process is seen waiting for a lock, asked again until it is or the wait is over.
     *
     * @param  int  $pid  The process.
     */
    private function seenWaiting(int $pid): bool
    {
        $until = hrtime(true) + self::WAIT_SECONDS * 1_000_000_000;
        $asked = $this->connection()->prepare('SELECT wait_event_type FROM pg_stat_activity WHERE pid = ?');
        while (hrtime(true) < $until) {
            $asked->execute([$pid]);
            if ($asked->fetchColumn() === 'Lock') {
                return true;
            }
        }

        return false;
    }
}
