<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Registrations\Registration;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\SessionChangeRequests\ConcurrentChangeRequestApproval;

/**
 * A request to move a class acted on twice at once (docs/design.md EVT-11): each act in a process of its
 * own, released together from a gate. Two approvals: one approves it and makes the move, the other is
 * refused as decided already, and the session is moved once. An approval against a withdrawal or a decline:
 * one of the two is done and the other refused as decided already, and the session is moved only where the
 * approval was done. An approval against an admin's cancel of the class: the session is canceled either
 * way, and the request is approved and the session moved first, or withdrawn by the cancel and the approval
 * refused. A person registering while the instructor asks for the class to be canceled, nobody being
 * signed up before: the person is registered and the request waits for an admin, or the session is canceled
 * at once and the registration is refused, and never both.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SessionChangeRequestRacesTest extends SessionChangeRequestsTestCase
{
    /** What an admin who runs sessions and decides change requests holds. */
    private const array EVENTS_ADMIN = [Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline, Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionPublish, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_a_request_approved_twice_at_once_makes_one_change(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $id = (string) $this->ask($session, $this->moveBody($session, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$first] = $this->signedIn(self::EVENTS_ADMIN);
        [$second] = $this->signedIn(self::EVENTS_ADMIN);
        $gate = 'test.gate:changeRequest-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentChangeRequestApproval::command($id, $first->public_id, $gate),
            ConcurrentChangeRequestApproval::command($id, $second->public_id, $gate),
        ]);

        sort($responses);
        $this->assertSame(['approved', 'changeRequestDecided'], $responses);
        $this->assertTrue($this->storedSession($session)->starts_at->equalTo($session->starts_at->addDays(3)));
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count(), 'The class is moved once.');
    }

    public function test_an_approval_against_a_withdrawal_or_a_decline_at_once_does_one_of_the_two(): void
    {
        foreach (['withdraw' => 'withdrawn', 'decline' => 'declined'] as $act => $done) {
            [$session, $teacher] = $this->taughtClass(10);
            $id = (string) $this->ask($session, $this->moveBody($session, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
            [$admin] = $this->signedIn(self::EVENTS_ADMIN);
            [$other] = $this->signedIn(self::EVENTS_ADMIN);
            $gate = 'test.gate:changeRequest-'.bin2hex(random_bytes(4));

            [$approval, $against] = $this->runTogether($gate, [
                ConcurrentChangeRequestApproval::command($id, $admin->public_id, $gate),
                ConcurrentChangeRequestApproval::command($id, ($act === 'withdraw' ? $teacher : $other)->public_id, $gate, $act),
            ]);

            $this->assertContains([$approval, $against], [['approved', 'changeRequestDecided'], ['changeRequestDecided', $done]], $act);
            $moved = $this->storedSession($session)->starts_at->equalTo($session->starts_at->addDays(3));
            $this->assertSame($approval === 'approved', $moved, 'The class is moved only where the approval was done: '.$act);
            $this->assertSame($approval === 'approved' ? 'approved' : $done, $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state->value);
        }
    }

    public function test_an_approval_while_an_admin_cancels_the_class_leaves_it_canceled_and_the_request_decided_once(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $id = (string) $this->ask($session, $this->moveBody($session, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$admin] = $this->signedIn(self::EVENTS_ADMIN);
        [$other] = $this->signedIn(self::EVENTS_ADMIN);
        $gate = 'test.gate:changeRequest-'.bin2hex(random_bytes(4));

        [$approval, $cancel] = $this->runTogether($gate, [
            ConcurrentChangeRequestApproval::command($id, $admin->public_id, $gate),
            ConcurrentChangeRequestApproval::command($id, $other->public_id, $gate, 'cancel', $session->public_id),
        ]);

        $this->assertSame('canceled', $cancel);
        $this->assertContains($approval, ['approved', 'changeRequestDecided']);
        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->assertSame($approval === 'approved' ? 'approved' : 'withdrawn', $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state->value);
        $this->assertSame($approval === 'approved' ? 1 : 0, DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count());
    }

    public function test_a_registration_and_an_instructors_cancel_at_once_end_in_one_of_two_ways(): void
    {
        for ($round = 0; $round < 6; $round++) {
            [$session, $teacher] = $this->taughtClass(10, signedUp: false);
            $member = $this->member(null);
            $gate = 'test.gate:changeAtOnce-'.bin2hex(random_bytes(4));

            [$registered, $asked] = $this->runTogether($gate, [
                ConcurrentRegistration::command($member->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
                ConcurrentChangeRequestApproval::command('', $teacher->public_id, $gate, 'ask', $session->public_id),
            ]);

            $this->assertContains([$registered, $asked], [['registered', 'pending'], ['sessionCanceled', 'approved']], 'Round '.$round);
            $canceled = $this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at !== null;
            $live = $this->stored(Registration::class)->where('session_id', $session->id)->whereNull('canceled_at')->count();
            $this->assertSame($asked === 'approved' ? [true, 0] : [false, 1], [$canceled, $live], 'Round '.$round);
        }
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
