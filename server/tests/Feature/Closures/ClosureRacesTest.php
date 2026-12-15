<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Closures\ConcurrentClosureDeclaration;

/**
 * Two closures declared at once over the same session (docs/design.md EVT-27, EVT-8): each in a process of
 * its own, released together from a gate. One declares and cancels the session, and posts its announcement;
 * the other finds it canceled and is refused, so the session is canceled once, its people refunded once, and
 * one announcement posted.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ClosureRacesTest extends ClosuresTestCase
{
    public function test_two_declarations_at_once_over_one_event_cancel_it_once(): void
    {
        $session = $this->aClass(5);
        [$first] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift]);
        [$second] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift]);
        $gate = 'test.gate:closure-'.bin2hex(random_bytes(4));
        $this->declaredElsewhere([$session->public_id]);

        $responses = $this->runTogether($gate, [
            ConcurrentClosureDeclaration::command([$session->public_id], $first->public_id, $gate),
            ConcurrentClosureDeclaration::command([$session->public_id], $second->public_id, $gate),
        ]);

        sort($responses);
        $this->assertSame(['declared', 'unknownReference'], $responses);
        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count(), 'The event is canceled once.');
        $this->assertSame(1, DB::table('announcements')->where('title', ConcurrentClosureDeclaration::title([$session->public_id]))->count(), 'One announcement is posted.');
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
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
