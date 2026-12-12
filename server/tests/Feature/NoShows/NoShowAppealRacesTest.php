<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\NoShows\ConcurrentNoShowAppealAct;

/**
 * Acts on one appealed no-show at the same moment, each in a process of its own, released together from a
 * gate (docs/design.md EVT-22): the one that holds the person first acts, and the other, which waits on
 * that row, meets what the first wrote. Two appeals make one; a decline and an excuse leave the appeal
 * declined or granted, never both, with one notice; an appeal and an excuse leave either an appeal
 * granted, with its notice, or no appeal, refused because the no-show no longer counts.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class NoShowAppealRacesTest extends NoShowAppealsTestCase
{
    public function test_two_appeals_at_once_make_one(): void
    {
        [$person, $missed] = $this->missedOne();

        $responses = $this->together([['appeal', $missed, $person], ['appeal', $missed, $person]]);

        $this->assertSame(['appealClosed', 'appealed'], $responses);
        $this->assertSame(1, $this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->count());
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'noShow.appealed')->whereRaw("ids->>'eventRegistrationId' = ?", [$missed->public_id])->count());
    }

    public function test_a_decline_and_an_excuse_at_once_leave_it_declined_or_granted_with_one_notice(): void
    {
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);
        $admin = $this->people->person();

        $responses = $this->together([['decline', $missed, $admin], ['excuse', $missed, $admin]]);

        $declined = $this->appealOf($missed)->declined_at !== null;
        $this->assertSame($declined ? ['declined', 'excused'] : ['appealClosed', 'excused'], $responses);
        $this->assertSame([$declined ? 1 : 0, $declined ? 0 : 1], [$this->noticeJobs('events.noShowAppealDeclined', $appeal), $this->noticeJobs('events.noShowAppealGranted', $appeal)], 'Declined or granted, and told once.');
    }

    public function test_an_appeal_and_an_excuse_at_once_leave_it_granted_or_unmade(): void
    {
        [$person, $missed] = $this->missedOne();
        $admin = $this->people->person();

        $responses = $this->together([['appeal', $missed, $person], ['excuse', $missed, $admin]]);

        $appeal = $this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->first();
        $this->assertSame($appeal !== null ? ['appealed', 'excused'] : ['appealClosed', 'excused'], $responses);
        $this->assertSame($appeal !== null ? 1 : 0, $appeal === null ? 0 : $this->noticeJobs('events.noShowAppealGranted', $appeal), 'An appeal made first is granted by the excuse, and told once.');
    }

    /**
     * Run some acts together, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: Registration, 2: Person}>  $acts  Each act, its registration and who acts.
     * @return list<string> What each printed, sorted.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:noShowAppeal-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $registration, $who]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentNoShowAppealAct::command($act, $registration->public_id, $who->public_id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($running as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }
        sort($responses);

        return $responses;
    }

    /**
     * How many jobs that send one notice of an appeal wait.
     *
     * @param  string  $notice  The notice's key.
     * @param  NoShowAppeal  $appeal  The appeal.
     */
    private function noticeJobs(string $notice, NoShowAppeal $appeal): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendNoShowAppealNotice%')->where('payload', 'like', '%'.$notice.'%')->where('payload', 'like', '%'.$appeal->public_id.'%')->count();
    }
}
