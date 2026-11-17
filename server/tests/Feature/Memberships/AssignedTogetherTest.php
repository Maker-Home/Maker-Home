<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Membership;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentAssignment;

/**
 * One assignMembership sent twice at once with one idempotency key and one body (docs/design.md API-4,
 * R64, R228): each runs in a process of its own, released together from a gate, so the two truly meet on
 * the real advisory lock of the key and the real commit. One membership is assigned and announced once;
 * both are answered the same 201, or the second, still waiting on the first, is answered
 * `idempotencyKeyInFlight`.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AssignedTogetherTest extends MembershipsTestCase
{
    public function test_two_assignments_with_one_key_sent_together_assign_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersMembershipAssign]);
        $holder = $this->people->person();
        $body = ['personId' => $holder->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => true, 'reason' => 'Helps every week.'];
        $headers = [...$as, 'Idempotency-Key' => 'together-'.$this->unknownId()->value];

        $answers = $this->sendTogether($body, $headers, 2);

        $assigned = $this->stored(Membership::class)->where('person_id', $holder->id)->pluck('public_id')->all();
        $this->assertCount(1, $assigned, 'The person holds one membership.');
        $announced = DB::table('hook_outbox')->where('name', HookName::MembershipStarted->value)->where('ids', 'like', '%'.$assigned[0].'%')->count();
        $this->assertSame(1, $announced, 'It is announced once.');
        $statuses = array_map(static fn (array $answer): int => $answer[0], $answers);
        sort($statuses);
        $this->assertSame(201, $statuses[0]);
        foreach ($answers as [$status, $answer]) {
            if ($status === 201) {
                $this->assertSame($assigned[0], $answer['id'] ?? null, 'Each 201 names the one membership.');
            } else {
                $this->assertSame(409, $status);
                $this->assertSame('idempotencyKeyInFlight', $answer['error']['code'] ?? null);
            }
        }
    }

    /**
     * Send one call from several processes at once, released from one gate, and give each answer.
     *
     * @param  array<string, string|bool>  $body  The call's body.
     * @param  array<string, string>  $headers  Its headers, the token and the key among them.
     * @param  int  $count  How many processes send it.
     * @return list<array{0: int, 1: array<string, mixed>}> Each answer's status and body.
     */
    private function sendTogether(array $body, array $headers, int $count): array
    {
        $gate = 'test.gate:assign-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach (range(1, $count) as $sender) {
            $call = ['body' => $body, 'headers' => $headers, 'address' => '2001:db8:17:ff::'.dechex($sender), 'gate' => $gate];
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAssignment::command($call)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $answers[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $answers;
    }
}
