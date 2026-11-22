<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Referrals\ReferralRewardType;
use App\Enums\Referrals\ReferralSettlement;
use App\Models\Ledger\Credit;
use App\Models\Memberships\FreeMonthGrant;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Referrals\ConcurrentReferralWrite;

/**
 * Referrals settled at the same moment, each run in a process of its own, released together from a gate
 * (docs/design.md REF-4): two runs of the daily job at once give a referral's free months or its credit
 * once, under the referral's row.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SettleReferralsRacesTest extends ReferralSettlingTestCase
{
    public function test_two_runs_at_once_give_free_months_once(): void
    {
        foreach (range(1, 3) as $round) {
            $referral = $this->referralOf($this->referrer());
            $this->monthlyTerms($referral, [true, true, true]);

            $this->together([['settle', []], ['settle', []]], ReferralRewardType::FreeMonths);

            $this->assertSame(1, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->count(), 'One grant, round '.$round.'.');
            $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement);
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $referral->public_id)->where('action', 'updated')->count(), 'Settled once, round '.$round.'.');
        }
    }

    public function test_two_runs_at_once_give_credit_once(): void
    {
        foreach (range(1, 3) as $round) {
            $referrer = $this->referrer();
            $referral = $this->referralOf($referrer);
            $this->monthlyTerms($referral, [true, true, true]);

            $this->together([['settle', []], ['settle', []]], ReferralRewardType::Credit);

            $this->assertSame(1, $this->stored(Credit::class)->where('payer_person_id', $referrer->id)->count(), 'One credit, round '.$round.'.');
            $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement);
        }
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $acts  Each act and what it is given.
     * @param  ReferralRewardType  $reward  The type of reward a referral gives.
     * @return list<string>
     */
    private function together(array $acts, ReferralRewardType $reward): array
    {
        $gate = 'test.gate:referrals-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($acts as [$act, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentReferralWrite::command($act, $values, self::CURRENCY, $reward->value, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
