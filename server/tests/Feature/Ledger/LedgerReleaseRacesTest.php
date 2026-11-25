<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Ledger\NewPayment;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\Ledger\ConcurrentLedgerWrite;

/**
 * A release of credit that meets an order of a charge of the same line (docs/design.md PAY-41, PAY-16;
 * the one order of locks in the Ledger's class comment): the release takes the payer's payment-methods
 * lock before their ledger lock, as every order of a charge does, so it waits for an order not yet
 * committed and then finds that charge on its way and leaves the line to it. The release runs in a process
 * of its own, let go from a gate while the test's transaction holds the order, and the test commits the
 * order only once the release is waiting on a lock or has finished, so the two truly meet.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LedgerReleaseRacesTest extends PaymentsTestCase
{
    /** How long the test waits for the release to wait or finish, in seconds. */
    private const float WAIT_SECONDS = 30.0;

    public function test_a_release_beside_an_order_of_a_charge_of_the_same_line_leaves_the_line_to_the_charge(): void
    {
        $payer = $this->people->person();
        $this->savedFake($payer, $this->fakePlugin());
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $payment = $this->awaiting($payer, 3000);
        $gate = 'test.gate:release-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentLedgerWrite::command('release', [$payment->public_id, $this->people->person()->public_id], self::CURRENCY, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The release did not get ready.');

        $charge = DB::transaction(function () use ($invoice, $gatekeeper, $gate, $process): Charge {
            $charge = $this->payments->charge($invoice);
            $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
            $this->waitUntilWaitingOrDone($gatekeeper, $process);

            return $charge;
        });

        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The release failed: {$answer} {$errors}");
        $this->assertSame('', $errors);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'The charge was ordered.');
        $this->assertSame(0, (int) $this->stored(PaymentAllocation::class)->whereNotNull('credit_id')->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $reader->linesOf($invoice)))->sum('amount'), 'The credit paid nothing of the line the charge pays.');
        $this->assertSame([2500, 3000], [$reader->view($invoice)->owed(), $reader->spendableTotal($payer)], 'The line is left to the charge, and the credit stays to spend.');
        DB::table('jobs')->where('payload', 'like', '%'.$charge->public_id.'%')->delete();
    }

    /**
     * Wait until another session of the run's database waits on a lock, or the release's process has
     * finished, whichever comes first.
     *
     * @param  \PDO  $watcher  A connection of its own.
     * @param  resource  $process  The release's process.
     *
     * @throws \RuntimeException When neither came within the time.
     */
    private function waitUntilWaitingOrDone(\PDO $watcher, mixed $process): void
    {
        $waiting = $watcher->prepare('SELECT count(*) FROM pg_locks WHERE NOT granted AND database = (SELECT oid FROM pg_database WHERE datname = current_database())');
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            $waiting->execute();
            if ((int) $waiting->fetchColumn() > 0 || ! proc_get_status($process)['running']) {
                return;
            }
        } while (microtime(true) < $until);

        throw new \RuntimeException('The release neither waited nor finished.');
    }

    /**
     * A connection of its own to the run's database.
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
     * A payment of the payer's kept whole as credit awaiting a decision.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units.
     */
    private function awaiting(Person $payer, int $amount): Payment
    {
        $payment = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money($amount), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }
}
