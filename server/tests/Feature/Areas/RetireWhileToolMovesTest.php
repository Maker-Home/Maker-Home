<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Areas\ConcurrentAreaRetire;

/**
 * A tool, a piece of hardware located at the area, or an area inside it, moved to another area while the
 * area it was in is retired, each in a process of its own (docs/design.md ACC-29, HW-5): the retiring locks
 * what it moves as it lists it, and the tree for an area, so the move waits for it, and what was moved ends
 * where the move put it, never pulled back out of an area the retiring did not name. The retiring waits at
 * a gate once it has listed what moves; the test lets it go once the move is either done or waiting on a
 * lock.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RetireWhileToolMovesTest extends AreasTestCase
{
    public function test_a_tool_moved_away_while_its_area_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);

        $this->moveWhileRetired($shop, $moveTo, 'moveTool', $tool, $elsewhere, '%tools%');

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), 'The tool stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_a_piece_of_hardware_moved_away_while_its_area_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);

        $this->moveWhileRetired($shop, $moveTo, 'moveHardware', $reader['id'], $elsewhere, '%hardware%');

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.id'), 'The piece stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_an_area_moved_away_while_the_area_it_is_inside_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);

        $this->moveWhileRetired($shop, $moveTo, 'moveArea', $room, $elsewhere, '%advisory_xact_lock%');

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'), 'The area stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    /**
     * Retire an area in one process and move something out of it in another, the retiring held at the
     * gate once it has listed what moves until the move is done or waiting on a lock, and see both done.
     *
     * @param  string  $areaId  The area retired.
     * @param  string  $moveTo  The area that takes what is inside.
     * @param  string  $act  `moveTool`, `moveHardware` or `moveArea`.
     * @param  string  $recordId  The tool, piece or area moved.
     * @param  string  $toId  Its new area.
     * @param  string  $waitsOn  A pattern of the statement the move waits in, as a lock held by the retiring stops it.
     */
    private function moveWhileRetired(string $areaId, string $moveTo, string $act, string $recordId, string $toId, string $waitsOn): void
    {
        $gate = 'test.gate:retire-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connect();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);

        $retiring = $this->start('retire', $gate, $areaId, $moveTo);
        $this->assertSame("listed\n", fgets($retiring[1][1]), 'The retiring did not list what moves.');
        $moving = $this->start($act, $gate, $recordId, $toId);
        $this->assertSame("ready\n", fgets($moving[1][1]), 'The move did not get ready.');
        $this->waitUntilDoneOrWaiting($gatekeeper, $moving[1][1], $waitsOn);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);

        $this->assertSame('done', $this->finish($retiring));
        $this->assertSame('done', $this->finish($moving));
    }

    /**
     * A connection of the test's own to the run's database, outside the test's transaction.
     */
    private function connect(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Start one process.
     *
     * @param  string  $act  `retire`, `moveTool`, `moveHardware` or `moveArea`.
     * @param  string  $gate  The gate a retiring waits at.
     * @param  string  $recordId  The area retired, or the tool, piece or area moved.
     * @param  string  $toId  The area that takes what is inside, or the new area of what is moved.
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(string $act, string $gate, string $recordId, string $toId): array
    {
        $process = proc_open([PHP_BINARY, '-r', ConcurrentAreaRetire::command($act, $gate, $recordId, $toId)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait until the move has printed its outcome, or another session of the run's database waits on a
     * lock in the statement named, as the move does on what the retiring locked.
     *
     * @param  \PDO  $gatekeeper  The test's own connection.
     * @param  resource  $output  What the move prints.
     * @param  string  $waitsOn  A pattern of the statement the move waits in.
     */
    private function waitUntilDoneOrWaiting(\PDO $gatekeeper, mixed $output, string $waitsOn): void
    {
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock' AND query ILIKE ?");
        for ($tries = 0; $tries < 600; $tries++) {
            $read = [$output];
            $none = [];
            if (stream_select($read, $none, $none, 0, 100000) === 1) {
                return;
            }
            $waiting->execute([DB::connection()->getDatabaseName(), $waitsOn]);
            if ((int) $waiting->fetchColumn() > 0) {
                return;
            }
        }
        $this->fail('The move neither finished nor waited.');
    }

    /**
     * Wait for a process to end and give what it printed.
     *
     * @param  array{0: resource, 1: array<int, resource>}  $started  The process and its pipes.
     */
    private function finish(array $started): string
    {
        [$process, $pipes] = $started;
        $outcome = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "A process failed: {$outcome} {$errors}");
        $this->assertSame('', $errors);

        return $outcome;
    }
}
