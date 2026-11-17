<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Certifications\ConcurrentGrant;

/**
 * One certification granted to one person twice at the same moment, each in a process of its own,
 * released together from a gate (docs/design.md CERT-4, CERT-6, R228): one grant starts the holding and
 * the other, which waits on the certification's row until the first commits, finds it held and is
 * refused, so the person holds one holding with one grant.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoGrantsAtOnceTest extends CertificationsTestCase
{
    public function test_two_grants_at_once_start_one_holding_and_the_other_is_refused_as_held(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 365]);
        $gate = 'test.gate:certificationGrant-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $senders = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentGrant::command($person->public_id, $id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $senders[] = [$process, $pipes];
        }
        foreach ($senders as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A sender did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($senders as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A sender failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole();
        $this->assertEqualsCanonicalizing(['certificationHeld', $holding->public_id], $answers);
        $this->assertSame(1, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->count());
    }
}
