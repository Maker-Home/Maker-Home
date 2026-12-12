<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Services\Access\CredentialScan;
use App\Support\Access\ScannedCredential;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Badges\BadgesTestCase;
use Tests\Support\Access\ConcurrentCredentialScan;

/**
 * One badge's code scanned twice at the same moment by the scan alone, with no decider, each in a process
 * of its own and a transaction of its own, released together from a gate (docs/design.md ACC-5, R228):
 * one scan uses the code and the other answers that it was used, since the second claim waits on the
 * first and finds it taken once that commits. The code is used once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoScansAtOnceTest extends BadgesTestCase
{
    public function test_one_code_scanned_twice_at_once_is_used_once_and_answered_as_used_once(): void
    {
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);
        DB::transaction(fn (): ScannedCredential => $this->app->make(CredentialScan::class)->scan($this->codeOfPhone($phone, $person, 3), now()->toDateTimeImmutable()));
        $code = $this->codeOfPhone($phone, $person, 1);

        $responses = $this->together($code, 2);

        sort($responses);
        $this->assertSame([
            '{"type":"badge","refusal":"badgeReplayed","notice":null}',
            '{"type":"badge","refusal":null,"notice":null}',
        ], $responses);
        $this->assertSame(1, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count());
    }

    /**
     * Scan one code from several processes at once, released from one gate.
     *
     * @param  string  $code  The code.
     * @param  int  $times  How many processes scan it.
     * @return list<string> What each process found.
     */
    private function together(#[\SensitiveParameter] string $code, int $times): array
    {
        $gate = 'test.gate:credentialScan-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $scanners = [];
        for ($i = 0; $i < $times; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentCredentialScan::command(['code' => $code, 'gate' => $gate])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $scanners[] = [$process, $pipes];
        }
        foreach ($scanners as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A scanner did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($scanners as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A scanner failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
