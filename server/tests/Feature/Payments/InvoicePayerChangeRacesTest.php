<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\ConcurrentPaymentsWork;

/**
 * A change of a household's payer while a charge of its invoice is being sent (docs/design.md MEM-2,
 * PAY-16): the worker reads who pays the invoice under a shared lock of the household's row, which the
 * change holds for update, so the two never overlap. A send that meets a change waits for it, reads the
 * new payer and drops the charge as `payerChanged`, charging nothing; sent together, either the charge
 * goes first and is taken, recorded for the former payer whose money paid the invoice, or the change goes
 * first and the charge is dropped with nothing taken and the invoice owed by the new payer. A change that
 * meets a write holding the payers' ledger locks waits for it before it takes any row, the ledger's one
 * order, which such a write keeps too, so the two never deadlock. Each piece runs in a process of its own.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class InvoicePayerChangeRacesTest extends PaymentsTestCase
{
    /** How long the test waits for the send to wait on the change, in seconds. */
    private const float MOST_WAIT_SECONDS = 20.0;

    public function test_a_send_that_meets_a_change_of_payer_waits_for_it_and_drops_the_charge(): void
    {
        ['household' => $household, 'new' => $new, 'invoice' => $invoice, 'charge' => $charge, 'token' => $token] = $this->ordered();
        $gate = 'test.gate:payerChange-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentPaymentsWork::command('carryOut', [$charge->public_id, $token], self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The send did not get ready.');
        $change = $this->connection();
        $change->beginTransaction();
        $change->prepare('UPDATE households SET payer_person_id = ? WHERE id = ?')->execute([$new->id, $household->id]);

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($change);
        $change->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The send failed: {$answer} {$errors}");
        $this->assertTrue($waited, 'The send waited for the change of payer.');
        $this->assertSame(['', 'taken 0'], [$errors, $answer], 'Nothing is taken on the former payer\'s method.');
        $dropped = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::PayerChanged->value], [$dropped->state, $dropped->detail]);
        $this->assertSame($new->id, $invoice->personKey());
    }

    public function test_a_send_and_a_change_of_payer_sent_together_leave_the_invoice_with_whoever_paid_or_owes_it(): void
    {
        ['household' => $household, 'former' => $former, 'new' => $new, 'invoice' => $invoice, 'charge' => $charge, 'token' => $token] = $this->ordered();

        [$sent, $changed] = $this->runTogether([
            ['carryOut', [$charge->public_id, $token]],
            ['changePayer', [$household->public_id, $new->public_id]],
        ]);

        $this->assertSame('changed', $changed);
        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $reader = $this->app->make(LedgerReader::class);
        if ($sent === 'taken 1') {
            $this->assertSame(PaymentsChargeState::Succeeded, $stored->state, 'The charge went first and was taken.');
            $this->assertSame($former->id, $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()->payer_person_id);
            $this->assertSame([0, $former->id], [$reader->view($invoice)->owed(), $invoice->personKey()], 'The former payer\'s money paid it, so it stays theirs.');
        } else {
            $this->assertSame('taken 0', $sent);
            $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::PayerChanged->value], [$stored->state, $stored->detail], 'The change went first.');
            $this->assertSame([2500, $new->id], [$reader->view($invoice)->owed(), $invoice->personKey()]);
        }
    }

    public function test_a_change_of_payer_that_meets_a_write_holding_the_ledger_locks_waits_before_it_takes_any_row(): void
    {
        $family = $this->fixture->family();
        [$household, $former, $new] = [$family['household'], $family['payer'], $family['adult']];
        $gate = 'test.gate:payerChange-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentPaymentsWork::command('changePayer', [$household->public_id, $new->public_id], self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The change did not get ready.');
        // A write that holds the payers' ledger locks and then takes their rows and the household's, as a
        // billing run and an assignment of a family plan do.
        $write = $this->connection();
        $write->beginTransaction();
        foreach ([$former, $new] as $payer) {
            $write->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([Ledger::payerLock($payer->id)]);
        }

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($write);
        $people = $write->prepare('SELECT count(*) FROM (SELECT id FROM people WHERE id IN (?, ?) FOR SHARE SKIP LOCKED) AS free');
        $people->execute([$former->id, $new->id]);
        $rows = $write->prepare('SELECT count(*) FROM (SELECT id FROM households WHERE id = ? FOR UPDATE SKIP LOCKED) AS free');
        $rows->execute([$household->id]);
        $taken = [(int) $people->fetchColumn() === 2, (int) $rows->fetchColumn() === 1];
        $write->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The change failed: {$answer} {$errors}");
        $this->assertTrue($waited, 'The change waited for the ledger locks.');
        $this->assertSame([true, true], $taken, 'While it waits for the ledger locks, the change holds no person\'s row and not the household\'s, so the write can take them.');
        $this->assertSame(['', 'changed'], [$errors, $answer]);
        $this->assertSame($new->id, $this->stored(Household::class)->whereKey($household->id)->sole()->payer_person_id);
    }

    /**
     * A household whose membership's next term is invoiced to its payer, and a charge of it ordered on the
     * payer's saved method and not yet sent: its job is taken off the test's queue, for a process of its
     * own to work.
     *
     * @return array{household: Household, former: Person, new: Person, invoice: Invoice, charge: Charge, token: string}
     */
    private function ordered(): array
    {
        $plugin = $this->fakePlugin();
        $family = $this->fixture->family();
        $former = $family['payer'];
        $token = $this->app->make(PaymentMethods::class)->tokenOf($this->savedFake($former, $plugin));
        $this->savedFake($family['adult'], $plugin);
        $term = new LineTerm($this->ledgerRows->day(21), $this->ledgerRows->day(50));
        $invoice = $this->ledger()->raise(new NewInvoice($former, LedgerInvoiceType::Renewal, [new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $family['membership']->public_id, 'Next term', $this->ledgerRows->money(2500), $term))], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $lines = array_values(array_filter($this->app->make(LedgerReader::class)->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        $charge = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($former, $lines, PaymentsChargeOrigin::InvoicePayment, 'Invoice', false)));
        $this->assertInstanceOf(Charge::class, $charge);
        DB::table('jobs')->where('queue', $this->queue)->where('payload', 'like', '%'.$charge->public_id.'%')->delete();

        return ['household' => $family['household'], 'former' => $former, 'new' => $family['adult'], 'invoice' => $invoice, 'charge' => $charge, 'token' => $token];
    }

    /**
     * Run pieces of work from several processes at once, released together from a gate, and give what
     * each printed.
     *
     * @param  list<array{0: string, 1: list<string>}>  $work  Each piece and what it is given.
     * @return list<string>
     */
    private function runTogether(array $work): array
    {
        $gate = 'test.gate:payerChange-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($work as [$piece, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPaymentsWork::command($piece, $values, self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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

    /**
     * A connection of its own to the run's database, outside the framework's.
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
     * Whether another session of the run's database comes to wait on a lock while a connection holds the
     * household's row, asked again until it does or the time runs out.
     *
     * @param  \PDO  $change  The connection that holds it, which is not counted.
     */
    private function waitsOnALock(\PDO $change): bool
    {
        $pid = $change->prepare('SELECT pg_backend_pid()');
        $pid->execute();
        $own = (int) $pid->fetchColumn();
        $asked = $this->connection()->prepare('SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> ?');
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $asked->execute([$own]);
            if ((int) $asked->fetchColumn() > 0) {
                return true;
            }
        }

        return false;
    }
}
