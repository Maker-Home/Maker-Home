<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentGraceExtension;

/**
 * The same extension of a membership's grace pressed twice at the same moment, each in a process of its
 * own, released together from a gate (docs/design.md PAY-26): one extension is made and both are answered
 * with it, under the membership's lock.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class GraceExtensionRacesTest extends MembershipsTestCase
{
    public function test_the_same_extension_pressed_twice_at_once_is_made_once(): void
    {
        $admin = $this->people->person();
        foreach (range(1, 3) as $round) {
            $memberships = $this->app->make(MembershipRepository::class);
            $membership = $memberships->create(new NewMembership($this->people->person(), $this->fixture->plan()));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day(-33), $this->fixture->day(-3), MembershipWriter::Payment));
            $act = [$membership->public_id, $admin->public_id, $this->fixture->day(5), 'Will pay on Friday.'];

            $outcomes = $this->together([$act, $act]);

            $made = $this->stored(GraceExtension::class)->where('membership_id', $membership->id)->pluck('public_id')->all();
            $this->assertCount(1, $made, 'One extension, round '.$round.'.');
            $this->assertSame([$made[0], $made[0]], $outcomes, 'Both are answered with it, round '.$round.'.');
        }
    }

    /**
     * Run extensions at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $acts  Each one's membership, admin, last day and reason.
     * @return list<string> What each printed.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:grace-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$membershipId, $adminId, $until, $reason]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentGraceExtension::command($gate, $membershipId, $adminId, $until, $reason)],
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
