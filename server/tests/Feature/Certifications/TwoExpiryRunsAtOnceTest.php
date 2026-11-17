<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HookName;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Certifications\ConcurrentExpiryRun;

/**
 * Two runs of the announcement of certifications' expiry at the same moment (docs/design.md CERT-8): each
 * runs in a process of its own, released together from a gate, so their claims truly meet. A holding
 * whose renewal opens today is announced once, by one of them, and neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoExpiryRunsAtOnceTest extends CertificationsTestCase
{
    public function test_two_runs_at_once_announce_a_moment_once(): void
    {
        // The runs work on the real clock: the holding is granted 30 days ago, so its renewal opens today.
        $this->travelTo(now()->subDays(30));
        $admin = $this->keeper();
        $holdingId = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers'], ['validityDays' => 60, 'renewalOpensDays' => 30, 'renewableDaysAfterExpiry' => 20]))->assertStatus(200)->json('id');
        $this->travelBack();
        $gate = 'test.gate:certificationExpiry-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $runs = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentExpiryRun::command($gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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

        $holding = $this->stored(CertificationHolding::class)->where('public_id', $holdingId)->sole();
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::CertificationExpiring->value)->where('ids->certificationHoldingId', $holdingId)->count());
        $this->assertSame(1, DB::table('certification_announcements')->whereIn('certification_grant_id', DB::table('certification_grants')->where('certification_holding_id', $holding->id)->select('id'))->count());
    }
}
