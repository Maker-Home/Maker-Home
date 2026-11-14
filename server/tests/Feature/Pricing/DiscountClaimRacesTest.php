<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ConcurrentDiscountClaim;

/**
 * Two orders that claim a code's last use, sent together (docs/design.md PAY-17; the plan's decision 11;
 * the DiscountRedemptions header): each runs in a process of its own, released together from a gate, so
 * they truly meet; the lock on the code's row lets one claim and refuses the other when it is ordered.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class DiscountClaimRacesTest extends PricingTestCase
{
    public function test_of_two_orders_sent_together_for_the_last_use_one_is_refused(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $payers = [$this->people->person(), $this->people->person()];

        $answers = $this->runTogether($code->code, $payers);

        sort($answers);
        $this->assertSame(['claimed', 'codeRefused'], $answers);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count());
    }

    /**
     * Claim one code from several processes at once, each for an order and a payer of its own, and give
     * what each printed.
     *
     * @param  string  $code  The code.
     * @param  list<Person>  $payers  The payer of each order.
     * @return list<string>
     */
    private function runTogether(string $code, array $payers): array
    {
        $gate = 'test.gate:discountClaim-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($payers as $payer) {
            $command = ConcurrentDiscountClaim::command($code, $payer->public_id, 'sampleCharge'.$this->ids->next()->value, $this->fixture->day(0), $gate);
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
