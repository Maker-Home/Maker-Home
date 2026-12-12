<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\HookName;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\ConcurrentSignAgainRun;

/**
 * Two runs of the announcement of signing an agreement again at the same moment (docs/design.md AGR-3):
 * each runs in a process of its own, released together from a gate, so their claims truly meet. A person
 * asked to sign a new version is announced once, by one of them, and neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoSignAgainRunsAtOnceTest extends AgreementsTestCase
{
    public function test_two_runs_at_once_announce_a_moment_once(): void
    {
        // The runs work on the real clock: what they read is signed and published a day before it.
        $this->travelTo(CarbonImmutable::now()->subDay());
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), 20));
        $this->travelBack();
        $gate = 'test.gate:signAgain-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $runs = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentSignAgainRun::command($gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $runs[] = [$process, $pipes];
        }
        foreach ($runs as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A run did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        foreach ($runs as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A run failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertMatchesRegularExpression('/^\d+$/', $outcome);
        }

        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::AgreementSignAgainDue->value)->whereRaw("ids->>'personId' = ?", [$person->public_id])->count());
        $this->assertSame(1, DB::table('agreement_announcements')->where('person_id', $person->id)->where('document_id', $agreement->id)->count());
    }
}
