<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Areas\ConcurrentAreaRetire;

/**
 * A tool moved to another area while the area it was in is retired, each in a process of its own
 * (docs/design.md ACC-29): the retiring locks what it moves as it lists it, so the move of the tool waits
 * for it, and the tool ends where the move put it, never pulled back out of an area the retiring did not
 * name. The retiring waits at a gate once it has listed what moves; the test lets it go once the move of
 * the tool is either done or waiting on a lock.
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
        $gate = 'test.gate:retire-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connect();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);

        $retiring = $this->start('retire', $gate, $shop, $moveTo);
        $this->assertSame("listed\n", fgets($retiring[1][1]), 'The retiring did not list what moves.');
        $moving = $this->start('moveTool', $gate, $tool, $elsewhere);
        $this->assertSame("ready\n", fgets($moving[1][1]), 'The move of the tool did not get ready.');
        $this->waitUntilDoneOrWaiting($gatekeeper, $moving[1][1]);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);

        $this->assertSame('done', $this->finish($retiring));
        $this->assertSame('done', $this->finish($moving));
        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), 'The tool stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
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
     * @param  string  $act  `retire` or `moveTool`.
     * @param  string  $gate  The gate a retiring waits at.
     * @param  string  $recordId  The area retired, or the tool moved.
     * @param  string  $toId  The area that takes what is inside, or the tool's new area.
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(string $act, string $gate, string $recordId, string $toId): array
    {
        $process = proc_open([PHP_BINARY, '-r', ConcurrentAreaRetire::command($act, $gate, $recordId, $toId)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait until the move of the tool has printed its outcome, or another session of the run's database
     * waits on a lock, as the move does on the tool the retiring locked.
     *
     * @param  \PDO  $gatekeeper  The test's own connection.
     * @param  resource  $output  What the move prints.
     */
    private function waitUntilDoneOrWaiting(\PDO $gatekeeper, mixed $output): void
    {
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock' AND query ILIKE '%tools%'");
        for ($tries = 0; $tries < 600; $tries++) {
            $read = [$output];
            $none = [];
            if (stream_select($read, $none, $none, 0, 100000) === 1) {
                return;
            }
            $waiting->execute([DB::connection()->getDatabaseName()]);
            if ((int) $waiting->fetchColumn() > 0) {
                return;
            }
        }
        $this->fail('The move of the tool neither finished nor waited.');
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
