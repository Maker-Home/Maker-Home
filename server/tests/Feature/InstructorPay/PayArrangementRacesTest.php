<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InstructorPay\ConcurrentPaySet;

/**
 * Sets of how the instructors of a class are paid sent together (docs/design.md INS-3): each in a process
 * of its own, released together from a gate. Of two sets at once of a class submitted with none set, the
 * class's lock lets one write what the class keeps and the other is refused as submitted, so its shares
 * are kept once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PayArrangementRacesTest extends InstructorPayTestCase
{
    public function test_of_two_sets_at_once_of_a_class_submitted_with_none_set_one_is_taken(): void
    {
        [$session, [$teacher]] = $this->taughtClass(2);
        $this->submitAttendance($session, $teacher);
        $gate = 'test.gate:paySet-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [ConcurrentPaySet::command($session->public_id, $gate), ConcurrentPaySet::command($session->public_id, $gate)]);

        sort($responses);
        $this->assertSame(['attendanceSubmitted', 'set'], $responses);
        $this->assertSame('none', $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->sole()->type);
        $this->assertSame(2, $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->count(), 'Its shares are kept once.');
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
