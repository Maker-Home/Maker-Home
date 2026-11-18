<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\EventChangeRequests\ConcurrentChangeRequestApproval;

/**
 * A request to move a class decided twice at once (docs/design.md EVT-11): each approval in a process of
 * its own, released together from a gate. One approves it and makes the move; the other is refused as
 * decided already, and the class is moved once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventChangeRequestRacesTest extends EventChangeRequestsTestCase
{
    public function test_a_request_approved_twice_at_once_makes_one_change(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $meeting = $this->meetings($event)[0];
        $id = (string) $this->ask($event, $this->moveBody($event, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$first] = $this->signedIn([Permission::EventsEventManage]);
        [$second] = $this->signedIn([Permission::EventsEventManage]);
        $gate = 'test.gate:changeRequest-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentChangeRequestApproval::command($id, $first->public_id, $gate),
            ConcurrentChangeRequestApproval::command($id, $second->public_id, $gate),
        ]);

        sort($answers);
        $this->assertSame(['approved', 'changeRequestDecided'], $answers);
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at->addDays(3)));
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count(), 'The class is moved once.');
    }

    /**
     * Start each command, wait until each is ready at the gate, open the gate, and read each answer.
     *
     * @param  string  $gate  The session lock the processes wait at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed, in the order started.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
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

        return $answers;
    }
}
