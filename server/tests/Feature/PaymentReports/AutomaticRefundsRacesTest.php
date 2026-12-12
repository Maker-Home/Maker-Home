<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\ConcurrentPaymentsWork;

/**
 * The refund made at once of what a charge could not apply, sent together with what else may touch its
 * money (docs/design.md PAY-24, PAY-10, PAY-16): each piece runs in a process of its own, released together
 * from a gate, so they truly meet. The worker's run and a hand settlement of one charge give one payment and
 * one order; a refund at once failing while the treasurer releases the credit, or orders a refund of it,
 * lets one of them win and nothing go back twice; a void of a line of the charge, by another payer of the
 * household, meets the recording of its payment and both finish; and the recording of a charge takes the
 * rows of its payers in the order of their keys, as a merge does, so the two never deadlock.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AutomaticRefundsRacesTest extends PaymentReportsTestCase
{
    public function test_the_workers_run_and_a_hand_settlement_of_one_charge_order_one_refund_at_once(): void
    {
        ['charge' => $charge, 'token' => $token] = $this->voidedWhileOut();

        $responses = $this->runTogether([
            ['carryOutTaken', [$charge->public_id, $token]],
            ['settleByHand', [$charge->public_id, 'fake-ch-by-hand', $this->ledgerRows->day(0)]],
        ]);

        $this->assertContains($responses, [['taken 0', RefusalCode::ChargeNotStuck->value], ['taken 0', PaymentsChargeState::Succeeded->value]], 'One of them settled it, and the other found it settled; the company took it once.');
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([1300, 1300, null], [$order->amount, $order->credit_amount, $order->ordered_by_person_id], 'One order, of the whole credit, by nobody.');
        $this->assertSame(0, $this->orders()->creditLeftOf($payment));
    }

    public function test_a_refund_at_once_failing_while_the_treasurer_releases_the_credit_lets_one_win(): void
    {
        ['payment' => $payment, 'order' => $order] = $this->orderedAtOnce();
        [$admin] = $this->admin();

        [$carried, $released] = $this->runTogether([
            ['carryOutRefund', [$order->public_id]],
            ['release', [$payment->public_id, $admin->public_id]],
        ]);

        $this->assertSame(PaymentReportsRefundState::Failed->value, $carried);
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $payment->id)->count(), 'Nothing went back.');
        $releases = $this->stored(CreditRelease::class)->whereIn('credit_id', DB::table('credits')->select('id')->where('from_payment_id', $payment->id))->count();
        if ($released === 'released') {
            $this->assertSame([0, 1], [$this->orders()->creditLeftOf($payment), $releases], 'The failure went first, and the release took the credit.');
        } else {
            $this->assertSame(RefusalCode::RefundUnderWay->value, $released, 'The release went first and was refused while the refund held the credit.');
            $this->assertSame([1300, 0], [$this->orders()->creditLeftOf($payment), $releases]);
        }
    }

    public function test_a_refund_at_once_failing_while_the_treasurer_orders_a_refund_lets_one_win(): void
    {
        ['payment' => $payment, 'order' => $order] = $this->orderedAtOnce();
        [$admin] = $this->admin();

        [$carried, $ordered] = $this->runTogether([
            ['carryOutRefund', [$order->public_id]],
            ['orderRefund', [$payment->public_id, $admin->public_id, '1300']],
        ]);

        $this->assertSame(PaymentReportsRefundState::Failed->value, $carried);
        $under = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->whereNotIn('state', [PaymentReportsRefundState::Failed->value])->get();
        if ($ordered === RefusalCode::RefundTooLarge->value) {
            $this->assertCount(0, $under, 'The treasurer\'s order went first and was too large while the refund held the credit.');
            $this->assertSame(1300, $this->orders()->creditLeftOf($payment));
        } else {
            $this->assertCount(1, $under, 'The failure went first, and the treasurer\'s order holds the credit alone.');
            $treasurers = $under->first();
            $this->assertInstanceOf(RefundOrder::class, $treasurers);
            $this->assertSame([$ordered, $admin->id], [$treasurers->public_id, $treasurers->ordered_by_person_id]);
            $this->assertSame(0, $this->orders()->creditLeftOf($payment));
        }
    }

    public function test_a_void_by_another_payer_of_the_household_meets_the_recording_of_the_charge_and_both_finish(): void
    {
        // Both finish with the money consistent. It proves no order of locks: a void's shared read of the
        // payer's row waits on the recording's own lock of that row before it takes any ledger lock, so it
        // passes whichever order the recording takes the other rows in. The next test proves the order.
        $plugin = $this->fakePlugin();
        $family = $this->fixture->family();
        // The household's invoice was raised for its former payer, and the adult pays it now.
        $invoice = $this->ledgerRows->invoice($family['payer'], [1300, 700], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($family['household'], $family['adult']));
        $payer = $family['adult'];
        $token = $this->app->make(PaymentMethods::class)->tokenOf($this->savedFake($payer, $plugin));
        [$voided] = $this->linesOf($invoice);
        $charge = $this->payments->charge($invoice);
        $this->assertSame($payer->id, $charge->person_id, 'The household\'s new payer pays the invoice raised for the former one.');
        DB::table('jobs')->where('queue', $this->queue)->where('payload', 'like', '%'.$charge->public_id.'%')->delete();
        [$admin] = $this->admin();

        [$carried, $void] = $this->runTogether([
            ['carryOut', [$charge->public_id, $token]],
            ['void', [$invoice->public_id, $voided->public_id, $admin->public_id]],
        ]);

        $this->assertSame('voided', $void);
        $this->assertContains($carried, ['taken 0', 'taken 1']);
        $settled = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertContains($settled->state, [PaymentsChargeState::Succeeded, PaymentsChargeState::Dropped]);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->first();
        if ($payment instanceof Payment) {
            $this->assertSame(0, $this->orders()->creditLeftOf($payment), 'Whatever the void left of the charge awaiting is held by its refund at once.');
            $this->assertLessThanOrEqual(1, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count());
        }
    }

    public function test_the_recording_of_a_charge_takes_its_payers_rows_in_the_order_of_their_keys_as_a_merge_does(): void
    {
        $plugin = $this->fakePlugin();
        $family = $this->fixture->family();
        [$former, $payer] = [$family['payer'], $family['adult']];
        $this->assertLessThan($payer->id, $former->id, 'The former payer has the lower key.');
        // The household's invoice was raised for its former payer, and the adult pays it now, so its line
        // names both of them.
        $invoice = $this->ledgerRows->invoice($former, [1300], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($family['household'], $payer));
        $token = $this->app->make(PaymentMethods::class)->tokenOf($this->savedFake($payer, $plugin));
        $this->travel(-(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 120))->seconds();
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->provider->actsWithoutAnswering = [];
        $this->travelBack();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $gate = 'test.gate:automaticRefunds-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentPaymentsWork::command('carryOutTaken', [$charge->public_id, $token], self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The worker did not get ready.');
        // A merge of the two takes their rows in the order of their keys: it holds the lower and waits.
        $merge = $this->connection();
        $merge->beginTransaction();
        $merge->prepare('SELECT id FROM people WHERE id = ? FOR UPDATE')->execute([$former->id]);

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($merge);
        $merge->exec('SET LOCAL lock_timeout = 1000');
        try {
            $merge->prepare('SELECT id FROM people WHERE id = ? FOR UPDATE')->execute([$payer->id]);
            $second = true;
        } catch (\PDOException) {
            $second = false;
        }
        $merge->rollBack();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The worker failed: {$answer} {$errors}");
        $this->assertTrue($waited, 'The recording waited on the lower key\'s row.');
        $this->assertTrue($second, 'While it waits there it holds no higher row, so the merge takes it and nothing deadlocks.');
        $this->assertSame(['', 'taken 0'], [$errors, $answer]);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_change_of_plan_takes_its_payers_rows_in_the_order_of_their_keys_as_a_charge_does(): void
    {
        // The payer of the term's line has the lower key, the holder the higher: a charge of that payer
        // takes the lower row first, and so must the change.
        $payer = $this->people->person();
        $membership = $this->fixture->inGoodStanding();
        $this->assertLessThan($membership->person_id, $payer->id);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money(2500), new LineTerm($this->ledgerRows->day(-1), $this->ledgerRows->day(20)))),
        ], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $gate = 'test.gate:automaticRefunds-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentPaymentsWork::command('changePlan', [$membership->public_id], self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The change did not get ready.');
        // A charge of the payer holds the lower row, as it takes the rows in key order.
        $charge = $this->connection();
        $charge->beginTransaction();
        $charge->prepare('SELECT id FROM people WHERE id = ? FOR NO KEY UPDATE')->execute([$payer->id]);

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($charge);
        $charge->exec('SET LOCAL lock_timeout = 1000');
        try {
            $charge->prepare('SELECT id FROM people WHERE id = ? FOR SHARE')->execute([$membership->person_id]);
            $second = true;
        } catch (\PDOException) {
            $second = false;
        }
        $charge->rollBack();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The change failed: {$answer} {$errors}");
        $this->assertSame('', $errors);
        $this->assertTrue($waited, 'The change waited on the lower key\'s row.');
        $this->assertTrue($second, 'While it waits there it holds no higher row, so the charge takes it and nothing deadlocks.');
    }

    /**
     * A charge of one line of 1300 on a payer's saved method, sent long enough ago to be stuck with its
     * answer lost, whose line was voided meanwhile.
     *
     * @return array{charge: Charge, token: string, invoice: Invoice, line: InvoiceLine, payer: Person}
     */
    private function voidedWhileOut(): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $token = $this->app->make(PaymentMethods::class)->tokenOf($this->savedFake($payer, $plugin));
        $this->travel(-(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 120))->seconds();
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        [$line] = $this->linesOf($invoice);
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->provider->actsWithoutAnswering = [];
        $this->travelBack();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $void = DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 1300, 'Ended.', ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $void);

        return ['charge' => $charge, 'token' => $token, 'invoice' => $invoice, 'line' => $line, 'payer' => $payer];
    }

    /**
     * A charge whose line was voided while it was out, settled by hand, so its refund at once is ordered and
     * confirmed; its job is taken off the test's queue, for a process of its own to work.
     *
     * @return array{payment: Payment, order: RefundOrder}
     */
    private function orderedAtOnce(): array
    {
        ['charge' => $charge] = $this->voidedWhileOut();
        $providerReference = (string) $this->provider->charges[$charge->public_id]->providerReference;
        $settled = DB::transaction(fn (): Charge|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($charge, $providerReference, $this->ledgerRows->day(0))));
        $this->assertInstanceOf(Charge::class, $settled);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame(PaymentReportsRefundState::Ordered, $order->state);
        DB::table('jobs')->where('queue', $this->queue)->where('payload', 'like', '%'.$order->public_id.'%')->delete();

        return ['payment' => $payment, 'order' => $order];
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
     * Whether another session of the run's database comes to wait on a lock while a connection holds a row,
     * asked again until it does or twenty seconds pass.
     *
     * @param  \PDO  $holder  The connection that holds it, which is not counted.
     */
    private function waitsOnALock(\PDO $holder): bool
    {
        $pid = $holder->prepare('SELECT pg_backend_pid()');
        $pid->execute();
        $own = (int) $pid->fetchColumn();
        $asked = $this->connection()->prepare('SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> ?');
        $until = hrtime(true) + 20_000_000_000;
        while (hrtime(true) < $until) {
            $asked->execute([$own]);
            if ((int) $asked->fetchColumn() > 0) {
                return true;
            }
        }

        return false;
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
        $gate = 'test.gate:automaticRefunds-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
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
