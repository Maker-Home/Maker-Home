<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Areas\ConcurrentAreaMove;

/**
 * Two moves of areas at the same moment, each in a process of its own, released together from a gate
 * (docs/design.md D285): moving each of two areas inside the other at once makes no loop. The lock on
 * the tree lets one move go first, and the other then finds that its parent is inside the area it moves.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoAreaMovesAtOnceTest extends AreasTestCase
{
    public function test_two_crossing_moves_at_once_leave_no_loop(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $first = $this->area($admin['headers']);
            $second = $this->area($admin['headers']);

            $outcomes = $this->together([[$first, $second], [$second, $first]]);

            sort($outcomes);
            $this->assertSame(['done', 'parentNotAllowed'], $outcomes, 'One move goes, round '.$round.'.');
            $parents = DB::table('areas')->whereIn('public_id', [$first, $second])->whereNotNull('parent_id')->count();
            $this->assertSame(1, $parents, 'One area is inside the other, and not both, round '.$round.'.');
        }
    }

    /**
     * Run moves at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string}>  $moves  Each area and the area it goes inside.
     * @return list<string> What each printed.
     */
    private function together(array $moves): array
    {
        $gate = 'test.gate:areas-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($moves as [$areaId, $parentId]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentAreaMove::command($gate, $areaId, $parentId)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A move did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A move failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
