<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Tasks\ConcurrentTaskAssignment;

/**
 * Two people assigning one task at the same moment, each from the item as they read it (docs/design.md
 * QUE-2, API-26): each call runs in a process of its own, released together from a gate, so they truly meet
 * at the item's lock. One assigns the item and the other, sent with the same tag, is refused as changed since
 * it was read; neither fails, and one assignment is kept.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoAssignmentsAtOnceTest extends TasksTestCase
{
    public function test_of_two_assignments_at_once_from_the_same_tag_one_wins_and_the_other_is_refused(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $uri = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/assignee';
        $gate = 'test.gate:taskAssignment-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $callers = [];
        foreach ([$first, $second] as $worker) {
            $body = ['personId' => $worker['person']->public_id];
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentTaskAssignment::command($uri, $this->withTagOfWritten('PUT', $uri, $body, $worker['headers']), $body, $gate)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $callers[] = [$process, $pipes];
        }
        foreach ($callers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A caller did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($callers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A caller failed: {$outcome} {$errors}");
            $outcomes[] = $outcome;
            $this->assertSame('', $errors);
        }
        sort($outcomes);

        $this->assertSame(['200', '412 changedSinceRead'], $outcomes);
        $assignees = DB::table('task_assignments')->where('task_list_key', TaskListKey::GuardianMissing->value)->where('record_reference', $minor->public_id)->pluck('person_id')->all();
        $this->assertCount(1, $assignees);
        $this->assertContains((int) $assignees[0], [$first['person']->id, $second['person']->id]);
    }
}
