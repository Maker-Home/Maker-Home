<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Badges\BadgeEnrollment;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Registrations\CheckIns;
use App\Support\ActedBy;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\Registrations\ConcurrentCheckIn;
use Tests\Support\Registrations\ConcurrentCompletion;
use Tests\Support\Registrations\ConcurrentScan;
use Tests\Support\TestClock;

/**
 * Two check-ins of one registration at one meeting sent together (docs/design.md EVT-9), as two taps on
 * one name at once: each runs in a process of its own, released together from a gate, and the lock on the
 * registration's row makes one row, the other answered that the person is checked in already. A mark of
 * completion made while a submission of the class's attendance holds the event's row waits for it and
 * reads it (EVT-10), so no mark is left that the submission never gave effect to. A check-in that waited
 * for a change of the event's meetings reads its meeting again, and is refused where it is gone. One
 * badge's code scanned twice at once checks in once: the second scan waits on the first's claim of the
 * code and finds it taken (POR-12, ACC-5).
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class CheckInRacesTest extends AttendanceTestCase
{
    public function test_two_check_ins_of_one_registration_at_one_meeting_at_once_make_one_row(): void
    {
        $start = CarbonImmutable::now()->addMinutes(5)->toDateTimeImmutable();
        $event = $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $start, ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id]);
        $registration = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $gate = 'test.gate:checkIn-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentCheckIn::command($registration->public_id, $meeting->public_id, $gate),
            ConcurrentCheckIn::command($registration->public_id, $meeting->public_id, $gate),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['alreadyCheckedIn', 'checkedIn'], $sorted);
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
    }

    public function test_one_badge_code_scanned_twice_at_once_checks_in_once(): void
    {
        $start = CarbonImmutable::now()->addMinutes(5)->toDateTimeImmutable();
        $event = $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $start, ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $meeting = $this->meetings($event)[0];
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $code = $key->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1);
        $gate = 'test.gate:scan-'.bin2hex(random_bytes(4));
        $call = ['eventId' => $event->public_id, 'meetingId' => $meeting->public_id, 'code' => $code, 'headers' => $as, 'gate' => $gate];

        $responses = $this->runTogether($gate, [ConcurrentScan::command($call), ConcurrentScan::command($call)]);

        sort($responses);
        $this->assertSame(['201 checkedIn', '422 credentialNotAccepted'], $responses);
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
    }

    public function test_a_mark_of_completion_made_while_attendance_is_being_submitted_waits_for_it_and_is_refused(): void
    {
        $start = CarbonImmutable::now()->addMinutes(5)->toDateTimeImmutable();
        $event = $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $start, ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id]);
        $registration = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $this->assertInstanceOf(EventCheckIn::class, $this->app->make(CheckIns::class)->checkIn($event, $registration, $meeting, false, true, ActedBy::system()));
        $teacher = $this->people->person();
        $gate = 'test.gate:completion-'.bin2hex(random_bytes(4));
        $submission = $this->connection();
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentCompletion::command($registration->public_id, $teacher->public_id, $gate))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $ready = (string) fgets($pipes[1]);
        $this->assertStringStartsWith('ready ', $ready, 'The process did not get ready.');
        $pid = (int) substr(trim($ready), 6);

        // Where a submission stands once it holds the event's row and has set its moment, before it commits.
        $submission->beginTransaction();
        $submission->prepare('SELECT id FROM events WHERE id = ? FOR UPDATE')->execute([$event->id]);
        $submission->prepare('UPDATE events SET attendance_submitted_at = now() WHERE id = ?')->execute([$event->id]);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waiting = $gatekeeper->prepare('SELECT count(*) FROM pg_locks WHERE pid = ? AND NOT granted');
        $deadline = microtime(true) + 30.0;
        do {
            $waiting->execute([$pid]);
            $blocked = (int) $waiting->fetchColumn() > 0;
            $running = proc_get_status($process)['running'];
        } while (! $blocked && $running && microtime(true) < $deadline);
        $submission->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The process failed: {$answer} {$errors}");

        $this->assertSame('attendanceSubmitted', $answer, 'The mark waited for the submission and read it.');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at, 'No mark is left that the submission never saw.');
    }

    public function test_a_check_in_that_waited_for_a_change_of_the_meetings_is_refused_where_its_meeting_is_gone(): void
    {
        $start = CarbonImmutable::now()->addMinutes(5)->toDateTimeImmutable();
        $event = $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $start, ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id]);
        $registration = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $gate = 'test.gate:meetingGone-'.bin2hex(random_bytes(4));
        $change = $this->connection();
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentCheckIn::command($registration->public_id, $meeting->public_id, $gate))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The process did not get ready.');

        // Where a change of the event's meetings stands once it holds the event's row and has removed the meeting, before it commits.
        $change->beginTransaction();
        $change->prepare('SELECT id FROM events WHERE id = ? FOR UPDATE')->execute([$event->id]);
        $change->prepare('DELETE FROM event_meeting_areas WHERE event_meeting_id = ?')->execute([$meeting->id]);
        $change->prepare('DELETE FROM event_meetings WHERE id = ?')->execute([$meeting->id]);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event <> 'advisory'");
        $deadline = microtime(true) + 30.0;
        do {
            $waiting->execute();
            $blocked = (int) $waiting->fetchColumn() > 0;
            $running = proc_get_status($process)['running'];
        } while (! $blocked && $running && microtime(true) < $deadline);
        $change->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The process failed: {$answer} {$errors}");

        $this->assertSame('registrationNotValid', $answer, 'The check-in read its meeting again once it held the event.');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
    }

    /**
     * A database connection of the test's own, apart from the application's.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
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
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
