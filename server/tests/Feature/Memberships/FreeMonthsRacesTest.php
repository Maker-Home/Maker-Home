<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\FreeMonths;
use App\Models\Memberships\FreeMonthGrant;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentFreeMonths;

/**
 * Free months given and taken back at the same moment, each in a process of its own, released together from a
 * gate (docs/design.md PAY-73): two givings to one membership both land, under the membership's lock, and the
 * same taking back pressed twice takes the grant back once, under the payer's billing lock and the grant's.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class FreeMonthsRacesTest extends MembershipsTestCase
{
    public function test_two_givings_at_once_both_land(): void
    {
        $admin = $this->people->person();
        foreach (range(1, 3) as $round) {
            $membership = $this->fixture->inGoodStanding();
            $act = ['give', $membership->public_id, $admin->public_id];

            $outcomes = $this->together([$act, $act]);

            $made = array_values($this->stored(FreeMonthGrant::class)->where('membership_id', $membership->id)->pluck('public_id')->map(static fn (mixed $id): string => (string) $id)->all());
            $this->assertCount(2, $made, 'Two grants, round '.$round.'.');
            $this->assertSame($this->sorted($made), $this->sorted($outcomes), 'Each is answered with its own, round '.$round.'.');
            $this->assertSame([2], array_values($this->app->make(FreeMonths::class)->getMonthsLeftByMembership([$membership])));
        }
    }

    public function test_the_same_taking_back_pressed_twice_at_once_takes_it_back_once(): void
    {
        $admin = $this->people->person();
        foreach (range(1, 3) as $round) {
            $membership = $this->fixture->inGoodStanding();
            $grant = $this->app->make(FreeMonths::class)->grant($membership, 2, 'Thank you for helping.', ActedBy::person($admin), null);
            $this->assertInstanceOf(FreeMonthGrant::class, $grant);
            $act = ['takeBack', $grant->public_id, $admin->public_id];

            $outcomes = $this->together([$act, $act]);

            $this->assertSame([$grant->public_id.' taken back', $grant->public_id.' taken back'], $outcomes, 'Both are answered with it taken back, round '.$round.'.');
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $grant->public_id)->where('action', 'updated')->count(), 'It is taken back once, round '.$round.'.');
        }
    }

    /**
     * The grants' ids the acts printed, in order.
     *
     * @param  list<string>  $outcomes  What each printed.
     * @return list<string>
     */
    private function sorted(array $outcomes): array
    {
        sort($outcomes);

        return $outcomes;
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $acts  Each one's act, record and admin.
     * @return list<string> What each printed.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:freeMonths-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $recordId, $adminId]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentFreeMonths::command($gate, $act, $recordId, $adminId)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
