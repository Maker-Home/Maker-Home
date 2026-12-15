<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Hardware\Hardware;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Hardware\ConcurrentHardwareAct;

/**
 * Two pointings of one idle check-in tablet at two classes at the same moment, each in a process of its own,
 * released together from a gate (docs/design.md HW-11, AUD-1): one is taken and the other finds the tablet
 * taken, and the tablet is pointed at the class of the one taken, with one audit entry.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class CheckInTabletRacesTest extends CheckInTabletTestCase
{
    public function test_two_pointings_at_once_point_the_tablet_at_one_class(): void
    {
        [$first, $second] = $this->classesAtTheirStart(2);
        foreach (range(1, 3) as $round) {
            $tablet = $this->hardwareOf();
            $id = $tablet['hardware']->public_id;
            $before = DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $id)->where('action', 'updated')->count();

            $outcomes = $this->together([
                [ConcurrentHardwareAct::POINT, $id.':'.$first['event']->public_id.':'.$first['teacherPerson']->public_id],
                [ConcurrentHardwareAct::POINT, $id.':'.$second['event']->public_id.':'.$second['teacherPerson']->public_id],
            ]);

            $sorted = $outcomes;
            sort($sorted);
            $this->assertSame(['done', 'takenByAnother'], $sorted, 'One pointing is taken, round '.$round.'.');
            $pointed = $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_session_id');
            $this->assertSame($outcomes[0] === 'done' ? $first['event']->id : $second['event']->id, $pointed, 'It is pointed at the class of the one taken, round '.$round.'.');
            $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $id)->where('action', 'updated')->count() - $before, 'One entry, round '.$round.'.');
        }
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string}>  $acts  Each act and its subject.
     * @return list<string> What each printed, in the order given.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:tablet-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $subject]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentHardwareAct::command($gate, $act, $subject)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
