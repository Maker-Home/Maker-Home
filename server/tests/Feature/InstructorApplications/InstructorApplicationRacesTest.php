<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Models\InstructorApplications\InstructorApplication;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InstructorApplications\ConcurrentApplication;

/**
 * Instructor applications sent together (docs/design.md EVT-41): each in a process of its own, released
 * together from a gate. Of two applications of one member for one program, one is made and the other is
 * refused as applied already.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class InstructorApplicationRacesTest extends InstructorApplicationsTestCase
{
    public function test_of_two_applications_for_one_program_at_once_one_is_made(): void
    {
        $program = $this->neededProgram();
        [$person] = $this->member();
        $gate = 'test.gate:instructorApplication-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentApplication::command($person->public_id, $program->public_id, $gate),
            ConcurrentApplication::command($person->public_id, $program->public_id, $gate),
        ]);

        sort($responses);
        $this->assertSame(['alreadyApplied', 'made'], $responses);
        $this->assertSame(1, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());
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
