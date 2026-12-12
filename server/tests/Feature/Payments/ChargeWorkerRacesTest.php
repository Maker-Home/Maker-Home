<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Ledger\LedgerNotices;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\ConcurrentPaymentsWork;

/**
 * The charger's work sent together (docs/design.md PAY-16, MEM-14, R335): each piece runs in a process of
 * its own, released together from a gate, so they truly meet. Two workers of one charge in sending that
 * its company never had hold its lock in turn, so it is sent once and taken once; the payment of a charge
 * whose line was voided, recorded twice at once, is one payment, one credit and one message; and an order
 * that meets a merge of its payer either lands first and is moved to the person kept, or finds its payer
 * merged and orders nothing, so no charge ever names the person merged away.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ChargeWorkerRacesTest extends PaymentsTestCase
{
    public function test_two_workers_of_one_sent_charge_its_company_never_had_take_it_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $method = $this->savedFake($payer, $plugin);
        $token = $this->app->make(PaymentMethods::class)->tokenOf($method);
        $this->travel(-(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 120))->seconds();
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [2100]));
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'throw');
        $this->work();
        $this->travelBack();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        $responses = $this->runTogether([
            ['carryOut', [$charge->public_id, $token]],
            ['carryOut', [$charge->public_id, $token]],
        ]);

        sort($responses);
        $this->assertSame(['taken 0', 'taken 1'], $responses, 'One worker sent it; the other found it settled.');
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }

    public function test_a_charge_whose_line_was_voided_recorded_twice_at_once_is_one_payment_one_credit_and_one_message(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1700]);
        $line = $this->linesOf($invoice)[0];
        $void = DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 1700, 'Ended.', ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $void);
        $reference = 'charge.'.$this->unknownId()->value;
        $record = ['recordCharge', [$payer->public_id, $reference, '1700', $line->public_id, '1700']];

        $responses = $this->runTogether([$record, $record]);

        $payment = $this->stored(Payment::class)->where('reference', $reference)->sole();
        $this->assertSame([$payment->public_id, $payment->public_id], $responses, 'Both are answered with the one payment.');
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole();
        $this->assertSame([1700, true], [$credit->amount, $credit->awaiting_decision]);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'One message, and no receipt.');
    }

    public function test_an_order_sent_with_a_merge_of_its_payer_leaves_no_charge_on_the_person_merged_away(): void
    {
        $plugin = $this->fakePlugin();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->savedFake($merged, $plugin);
        $invoice = $this->ledgerRows->invoice($merged, [1500]);

        [$ordered, $merge] = $this->runTogether([
            ['order', [$invoice->public_id]],
            ['merge', [$kept->public_id, $merged->public_id]],
        ]);

        $this->assertSame('merged', $merge);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $merged->id)->count(), 'No charge names the person merged away.');
        if ($ordered === RefusalCode::NotFound->value) {
            $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $kept->id)->count(), 'The order found its payer merged and ordered nothing.');
        } else {
            $this->assertSame($kept->id, $this->stored(Charge::class)->where('public_id', $ordered)->sole()->person_id, 'The order landed first and the merge moved it.');
        }
    }

    /**
     * Run pieces of work from several processes at once, and give what each printed.
     *
     * @param  list<array{0: string, 1: list<string>}>  $work  Each piece and what it is given.
     * @return list<string>
     */
    private function runTogether(array $work): array
    {
        $gate = 'test.gate:paymentsWork-'.bin2hex(random_bytes(4));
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
