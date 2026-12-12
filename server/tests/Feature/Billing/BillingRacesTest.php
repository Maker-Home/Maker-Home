<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\Payments\Charge;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Billing\ConcurrentBillingRun;

/**
 * Two runs of one account for one day at once (docs/design.md PAY-16, PAY-33; decision 30 of the plan),
 * each in a process of its own: they raise one invoice and order one charge, by the origin key of the
 * payer and the day, whichever comes first, and the other answers what the first raised.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class BillingRacesTest extends BillingTestCase
{
    public function test_two_runs_of_one_account_for_one_day_at_once_raise_one_invoice_and_order_one_charge(): void
    {
        $payer = $this->payer();
        $today = now()->format('Y-m-d');
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::after($today, -30), MembershipTermDays::after($today, -1));

        $responses = $this->runTogether($payer->public_id, $today, 3);

        $this->assertCount(1, array_unique($responses), 'Each answers the one invoice and the one charge: '.implode(', ', $responses));
        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        [, $chargeId] = explode(' ', $responses[0]);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%'.$chargeId.'%')->count(), 'The charge\'s job is pushed once, on the list of calls to a payment company.');
        DB::table('jobs')->where('payload', 'like', '%'.$chargeId.'%')->delete();
    }

    /**
     * Run one account's billing from several processes at once, and give what each printed.
     *
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day billed.
     * @param  int  $processes  How many.
     * @return list<string>
     */
    private function runTogether(string $payerId, string $day, int $processes): array
    {
        $gate = 'test.gate:billingRun-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        for ($n = 0; $n < $processes; $n++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBillingRun::command($payerId, $day, self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
