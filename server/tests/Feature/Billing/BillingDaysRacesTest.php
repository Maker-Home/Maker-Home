<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\Billing\AccountBillingDay;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Billing\ConcurrentBillingDay;

/**
 * Two begins of one account's billing day sent together (docs/design.md PAY-33; the BillingDays header):
 * each runs in a process of its own, released together from a gate, so they truly meet; the account's
 * lock lets one write and the other read what it wrote, so one row stands and both are answered its day.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class BillingDaysRacesTest extends MembershipsTestCase
{
    public function test_two_begins_of_one_households_account_sent_together_leave_one_row(): void
    {
        // A household's account holds no person's row, so the account's lock alone keeps the two apart.
        ['membership' => $membership, 'household' => $household] = $this->fixture->family();

        $answers = $this->runTogether($membership->public_id, [$this->fixture->day(-3), $this->fixture->day(-2)]);

        $this->assertCount(1, array_unique($answers), 'Both are answered the one day that stands.');
        $this->assertContains($answers[0], [$this->fixture->day(-3), $this->fixture->day(-2)]);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count());
    }

    /**
     * Begin one membership's day from several processes at once, each from its own day, and give what
     * each printed.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  list<string>  $days  The day each begins from.
     * @return list<string>
     */
    private function runTogether(string $membershipId, array $days): array
    {
        $gate = 'test.gate:billingDay-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($days as $day) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBillingDay::command($membershipId, $day, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
