<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Memberships\FreeMonthCounts;
use App\Services\Memberships\FreeMonthService;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Billing\ConcurrentBillingRun;
use Tests\Support\Memberships\ConcurrentFreeMonths;

/**
 * A free month given or taken back at the moment a renewal is raised (docs/design.md PAY-73, PAY-33), each in
 * a process of its own: the run and a taking back take the payer's lock of the billing schedule in turn, so
 * either the renewal uses the month and the taking back is refused, or the grant is taken back and the renewal
 * is charged its price; and a month given as the run raises the renewal is either used by it or left whole for
 * the next. A month is never used twice and never lost.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class FreeMonthRenewalRacesTest extends BillingTestCase
{
    /** The gate both processes of a test wait at, made once for the test. */
    private ?string $gate = null;

    public function test_a_taking_back_racing_a_renewal_either_is_refused_with_the_month_used_or_leaves_the_renewal_charged(): void
    {
        $payer = $this->payer();
        $membership = $this->membershipDueToday($payer);
        $admin = $this->people->person();
        $grant = $this->app->make(FreeMonthService::class)->grant($membership, 1, 'Thank you for helping.', ActedBy::person($admin), null);
        $this->assertInstanceOf(FreeMonthGrant::class, $grant);

        [$run, $takeBack] = $this->together($payer, ConcurrentFreeMonths::command($this->gate(), 'takeBack', $grant->public_id, $admin->public_id));

        $line = $this->renewalLine($payer);
        if ($takeBack === 'freeMonthsUsed') {
            $this->assertSame([0, null, 0], [$line->amount, $this->chargeOf($payer)?->amount, $this->left($membership)], 'The renewal used the month first.');
            $this->assertNull($this->stored(FreeMonthGrant::class)->whereKey($grant->id)->sole()->taken_back_at);
        } else {
            $this->assertSame($grant->public_id.' taken back', $takeBack);
            $this->assertSame([2500, 2500, 0], [$line->amount, $this->chargeOf($payer)?->amount, $this->left($membership)], 'The grant was taken back first, so the renewal is charged its price.');
        }
        $this->assertStringStartsWith($this->renewalOf($payer)->public_id.' ', $run);
        $this->forgetJobs($payer, $grant->public_id);
    }

    public function test_a_month_given_as_a_renewal_is_raised_is_used_by_it_or_left_whole(): void
    {
        $payer = $this->payer();
        $membership = $this->membershipDueToday($payer);
        $admin = $this->people->person();

        [, $given] = $this->together($payer, ConcurrentFreeMonths::command($this->gate(), 'give', $membership->public_id, $admin->public_id));

        $grant = $this->stored(FreeMonthGrant::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame($grant->public_id, $given);
        $used = $this->app->make(FreeMonthCounts::class)->usedOf([$membership])[$membership->id];
        $this->assertSame(1, $used + $this->left($membership), 'The month is used once or left whole, never both and never lost.');
        $this->assertSame($used === 1 ? 0 : 2500, $this->renewalLine($payer)->amount);
        $this->forgetJobs($payer, $grant->public_id);
    }

    /**
     * The session lock the processes of this test wait at.
     */
    private function gate(): string
    {
        return $this->gate ??= 'test.gate:freeMonthRenewal-'.bin2hex(random_bytes(4));
    }

    /**
     * A monthly membership paid for the month through yesterday, so its renewal, a whole term, is due today.
     *
     * @param  Person  $payer  The payer.
     */
    private function membershipDueToday(Person $payer): Membership
    {
        $today = now()->format('Y-m-d');

        return $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::before($today));
    }

    /**
     * Run the payer's billing for today in one process and another act in a second, both let go at once from
     * the gate, and give what each printed: the run's first.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $other  The `php -r` code of the other act, waiting at this test's gate.
     * @return array{0: string, 1: string}
     */
    private function together(Person $payer, string $other): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$this->gate()]);
        $started = [];
        foreach ([ConcurrentBillingRun::command($payer->public_id, now()->format('Y-m-d'), self::CURRENCY, $this->folders->root, $this->gate()), $other] as $code) {
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$this->gate()]);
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

        return [$answers[0], $answers[1]];
    }

    /**
     * The payer's one renewal invoice.
     *
     * @param  Person  $payer  The payer.
     */
    private function renewalOf(Person $payer): Invoice
    {
        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals, 'One renewal is raised.');

        return $renewals[0];
    }

    /**
     * The line of the payer's one renewal.
     *
     * @param  Person  $payer  The payer.
     */
    private function renewalLine(Person $payer): InvoiceLine
    {
        return $this->linesOf($this->renewalOf($payer))[0];
    }

    /**
     * The payer's one charge, or null where none was ordered.
     *
     * @param  Person  $payer  The payer.
     */
    private function chargeOf(Person $payer): ?Charge
    {
        return $this->stored(Charge::class)->where('person_id', $payer->id)->first();
    }

    /**
     * The free months a membership has left.
     *
     * @param  Membership  $membership  The membership.
     */
    private function left(Membership $membership): int
    {
        return $this->app->make(FreeMonthCounts::class)->leftOf([$membership])[$membership->id];
    }

    /**
     * Take off the job queue what the processes pushed: the charge's job and the grant's notice.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $grantId  The grant's public id.
     */
    private function forgetJobs(Person $payer, string $grantId): void
    {
        $charge = $this->chargeOf($payer);
        if ($charge !== null) {
            DB::table('jobs')->where('payload', 'like', '%'.$charge->public_id.'%')->delete();
        }
        DB::table('jobs')->where('payload', 'like', '%'.$grantId.'%')->delete();
    }
}
