<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Support\Memberships\NewMembership;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Billing\ConcurrentBillingDay;

/**
 * Two begins of one account's billing day sent together (docs/design.md PAY-33; the BillingDays header):
 * each runs in a process of its own, released together from a gate, so they truly meet; the account's
 * lock lets one write and the other read what it wrote, so one row stands and both are answered its day.
 * A begin of a person's membership sent with the merge of that person into another (MEM-14): the merge
 * holds the person's row, so the begin lands on the person kept, or finds the person merged and writes
 * nothing; no row is left naming the person merged away.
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

        $responses = $this->runTogether($membership->public_id, [$this->fixture->day(-3), $this->fixture->day(-2)]);

        $this->assertCount(1, array_unique($responses), 'Both are answered the one day that stands.');
        $this->assertContains($responses[0], [$this->fixture->day(-3), $this->fixture->day(-2)]);
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count());
    }

    public function test_a_begin_sent_with_the_merge_of_its_payer_leaves_no_row_on_the_person_merged(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $membership = $this->memberships()->create(new NewMembership($merged, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships()->recordPeriod($membership, $this->fixture->day(-10), $this->fixture->day(20), MembershipWriter::Payment));
        $gate = 'test.gate:billingDayMerge-'.bin2hex(random_bytes(4));

        [$begun, $merge] = $this->runCommands([
            ConcurrentBillingDay::command($membership->public_id, $this->fixture->day(-10), $gate),
            ConcurrentBillingDay::mergeCommand($kept->public_id, $merged->public_id, $gate),
        ], $gate);

        $this->assertSame('merged', $merge);
        $this->assertContains($begun, [$this->fixture->day(-10), 'recordGone']);
        $this->assertSame(0, DB::table('billing_days')->where('person_id', $merged->id)->count(), 'Nothing is left on the person merged away.');
        $this->assertSame($begun === 'recordGone' ? 0 : 1, $this->stored(AccountBillingDay::class)->where('person_id', $kept->id)->count());
    }

    /**
     * The memberships part.
     */
    private function memberships(): MembershipRepository
    {
        return $this->app->make(MembershipRepository::class);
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

        return $this->runCommands(array_map(static fn (string $day): string => ConcurrentBillingDay::command($membershipId, $day, $gate), $days), $gate);
    }

    /**
     * Run several processes at once, released together from a gate, and give what each printed.
     *
     * @param  list<string>  $commands  The `php -r` code of each.
     * @param  string  $gate  The session lock they wait at.
     * @return list<string>
     */
    private function runCommands(array $commands, string $gate): array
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
