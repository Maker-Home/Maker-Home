<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\RandomSource;
use App\Models\People\Person;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ConcurrentDiscountClaim;
use Tests\Support\Pricing\ConcurrentDiscountCodeMaking;

/**
 * Two requests on one discount code sent together (docs/design.md PAY-17; the plan's decision 11; the
 * DiscountRedemptions and DiscountCodes headers): each runs in a process of its own, released together
 * from a gate, so they truly meet. Of two orders that claim a code's last use, the lock on the code's row
 * lets one claim and refuses the other when it is ordered; of two requests that make one code, as a
 * double press sends, the named lock on the code lets one make it and answers the other that it is taken.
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

        $gate = 'test.gate:discountClaim-'.bin2hex(random_bytes(4));
        $answers = $this->runTogether($gate, array_map(fn (Person $payer): string => ConcurrentDiscountClaim::command($code->code, $payer->public_id, 'sampleCharge'.$this->ids->next()->value, $this->fixture->day(0), $gate), $payers));

        sort($answers);
        $this->assertSame(['claimed', 'codeRefused'], $answers);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count());
    }

    public function test_of_two_requests_sent_together_to_make_one_code_one_makes_it_and_the_other_is_told_it_is_taken(): void
    {
        $code = PricingFixture::codeText($this->app->make(RandomSource::class));
        $gate = 'test.gate:discountCodeMaking-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [ConcurrentDiscountCodeMaking::command($code, $gate), ConcurrentDiscountCodeMaking::command(strtolower($code), $gate)]);

        sort($answers);
        $this->assertSame(['codeTaken', 'made'], $answers);
        $this->assertSame(1, DB::table('discount_codes')->where('code', $code)->count());
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string>
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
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
