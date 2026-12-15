<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Programs\Program;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Programs\ConcurrentProgramInstructor;

/**
 * Two people added to the instructors of a program that names no certification for its teachers yet, at
 * the same moment, each in a process of its own, released together from a gate (docs/design.md CERT-11):
 * the one that takes the program's row first makes the certification, and the other, which waits on that
 * row, finds it made and grants it, so the program names one certification and both hold it.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoInstructorsAddedAtOnceTest extends ProgramsTestCase
{
    public function test_two_additions_at_once_make_the_certification_once(): void
    {
        $program = $this->programs->forMembers();
        $people = [$this->people->person(), $this->people->person()];
        $gate = 'test.gate:programInstructor-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $adders = [];
        foreach ($people as $person) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentProgramInstructor::command($program->public_id, $person->public_id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $adders[] = [$process, $pipes];
        }
        foreach ($adders as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An adder did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        foreach ($adders as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An adder failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $this->assertSame('added', $answer);
        }

        $named = $this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id');
        $this->assertNotNull($named);
        $this->assertSame(1, $this->stored(Certification::class)->where('name', 'Instructor: '.$program->name)->count());
        foreach ($people as $person) {
            $this->assertSame($named, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole()->certification_id);
        }
    }
}
