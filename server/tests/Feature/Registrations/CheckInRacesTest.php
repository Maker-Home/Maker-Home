<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\EventCheckIn;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentCheckIn;

/**
 * Two check-ins of one registration at one meeting sent together (docs/design.md EVT-9), as two taps on
 * one name at once: each runs in a process of its own, released together from a gate, and the lock on the
 * registration's row makes one row, the other answered that the person is checked in already.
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

        $answers = $this->runTogether($gate, [
            ConcurrentCheckIn::command($registration->public_id, $meeting->public_id, $this->waiver->key, $gate),
            ConcurrentCheckIn::command($registration->public_id, $meeting->public_id, $this->waiver->key, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['alreadyCheckedIn', 'checkedIn'], $sorted);
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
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
