<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\PaymentAllocation;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Ledger\ConcurrentLedgerWrite;

/**
 * Writes of the ledger sent together (docs/design.md PAY-5, PAY-16, PAY-41, MEM-14; the Ledger header):
 * each runs in a process of its own, released together from a gate, so they truly meet. The payer's lock
 * lets one write of a payer's rows at a time, so two raises under one origin key raise one invoice, two
 * payments never pay the same part of a line, and two confirmations of one payout spend the credit once;
 * and a write that meets a merge either lands before it and is moved, or finds its payer merged and
 * writes nothing.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LedgerRacesTest extends LedgerTestCase
{
    public function test_two_raises_of_one_origin_key_sent_together_raise_one_invoice(): void
    {
        $payer = $this->people->person();
        $origin = 'renewal.together.'.$payer->public_id;

        $responses = $this->runTogether([
            ['raise', [$payer->public_id, $origin, $this->ledgerRows->day(0)]],
            ['raise', [$payer->public_id, $origin, $this->ledgerRows->day(0)]],
        ]);

        $this->assertSame($responses[0], $responses[1], 'Both are answered with the one invoice.');
        $this->assertSame(1, DB::table('invoices')->where('origin_key', $origin)->count());
        $this->assertSame(1, DB::table('invoices')->where('payer_person_id', $payer->id)->count());
    }

    public function test_two_payments_sent_together_for_one_line_pay_it_once_and_keep_the_rest_as_credit(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [1000], type: InvoiceLineType::MembershipTerm, forId: 'SampleMembership0000r1');
        $reader = $this->app->make(LedgerReader::class);
        $payer = $reader->view($invoice)->payer;
        [$line] = $reader->linesOf($invoice);

        $responses = $this->runTogether([
            ['pay', [$payer->public_id, $invoice->public_id, 'charge.together.a.'.$payer->public_id, $this->ledgerRows->day(0), '1000']],
            ['pay', [$payer->public_id, $invoice->public_id, 'charge.together.b.'.$payer->public_id, $this->ledgerRows->day(0), '1000']],
        ]);

        sort($responses);
        $this->assertSame(['handled 0', 'handled 1'], $responses, 'The line\'s handler runs once, in the payment that paid it in full.');
        $this->assertSame(1000, (int) $this->stored(PaymentAllocation::class)->where('invoice_line_id', $line->id)->sum('amount'));
        $this->assertSame([0, 1000], [$reader->balance($payer)->owed->amount, $reader->balance($payer)->inCredit->amount]);
    }

    public function test_two_confirmations_of_one_payout_sent_together_spend_the_credit_once(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        $this->ledger()->giveCredit($payer, $this->ledgerRows->money(1000), 'Goodwill.');
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(600), LedgerExternalMethod::Check, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);

        $responses = $this->runTogether([
            ['confirm', [$order->public_id, $admin->public_id]],
            ['confirm', [$order->public_id, $admin->public_id]],
        ]);

        $this->assertSame($responses[0], $responses[1], 'Both are answered with the one confirmation.');
        $this->assertSame(1, DB::table('credit_payouts')->where('credit_payout_order_id', $order->id)->count());
        $this->assertSame(400, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);
    }

    public function test_a_raise_sent_with_a_merge_of_its_payer_leaves_no_row_on_the_person_merged_away(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();

        [$raised, $merge] = $this->runTogether([
            ['raise', [$merged->public_id, 'renewal.merge-race.'.$merged->public_id, $this->ledgerRows->day(0)]],
            ['merge', [$kept->public_id, $merged->public_id]],
        ]);

        $this->assertSame('merged', $merge);
        $this->assertSame(0, DB::table('invoices')->where('payer_person_id', $merged->id)->count(), 'No invoice names the person merged away.');
        if ($raised === RefusalCode::NotFound->value) {
            $this->assertSame(0, DB::table('invoices')->where('payer_person_id', $kept->id)->count(), 'The raise found its payer merged and wrote nothing.');
        } else {
            $this->assertSame($kept->id, DB::table('invoices')->where('public_id', $raised)->value('payer_person_id'), 'The raise landed first and the merge moved it.');
        }
    }

    /**
     * Run several writes in processes of their own, released together, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $writes  Each write and what it is given.
     * @return list<string>
     */
    private function runTogether(array $writes): array
    {
        $gate = 'test.gate:ledgerWrite-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($writes as [$write, $values]) {
            $command = ConcurrentLedgerWrite::command($write, $values, self::CURRENCY, $gate);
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
