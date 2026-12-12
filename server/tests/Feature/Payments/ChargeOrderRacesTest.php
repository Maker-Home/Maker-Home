<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Payments\Charge;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\ConcurrentChargeOrder;

/**
 * Two presses that charge one invoice, sent together (docs/design.md PAY-16, API-4): each runs in a
 * process of its own, released together from a gate, so they truly meet; the payer's lock lets one order
 * the charge, and the other finds that charge paying the same lines and answers it, so one charge is
 * made.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ChargeOrderRacesTest extends PaymentsTestCase
{
    public function test_two_orders_of_one_invoice_sent_together_make_one_charge(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1700]);

        $responses = $this->runTogether($invoice->public_id, 2);

        $this->assertCount(1, array_unique($responses), 'Both answer the one charge.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        DB::table('jobs')->where('payload', 'like', '%'.$responses[0].'%')->delete();
    }

    /**
     * Order a charge of one invoice from several processes at once, and give what each printed.
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  int  $processes  How many.
     * @return list<string>
     */
    private function runTogether(string $invoiceId, int $processes): array
    {
        $gate = 'test.gate:chargeOrder-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        for ($n = 0; $n < $processes; $n++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentChargeOrder::command($invoiceId, self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
