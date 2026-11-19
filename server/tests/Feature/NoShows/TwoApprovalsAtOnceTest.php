<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\NoShows\ConcurrentBlockApproval;

/**
 * Two admins approving one block from registering at the same moment, each in a process of its own,
 * released together from a gate (docs/design.md EVT-21): the one that holds the person first approves it,
 * and the other, which waits on that row, finds it decided and is refused, so the block is approved once,
 * with one hook and one notice.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoApprovalsAtOnceTest extends RegistrationBlocksTestCase
{
    public function test_two_approvals_at_once_approve_it_once(): void
    {
        [, $block] = $this->waitingBlock();
        $admins = [$this->people->person(), $this->people->person()];
        $gate = 'test.gate:registrationBlock-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $approvers = [];
        foreach ($admins as $admin) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBlockApproval::command($block->public_id, $admin->public_id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $approvers[] = [$process, $pipes];
        }
        foreach ($approvers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An approver did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($approvers as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An approver failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        sort($answers);
        $this->assertSame(['approved', 'registrationBlockDecided'], $answers);
        $stored = $this->fresh($block);
        $this->assertSame('approved', $stored->state->value);
        $this->assertContains($stored->decided_by_person_id, array_map(static fn (Person $admin): int => $admin->id, $admins));
        $this->assertSame(1, $this->hooksOfBlock('registrationBlock.approved', $block));
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%SendRegistrationBlockNotice%')->where('payload', 'like', '%'.$block->public_id.'%')->count());
    }
}
