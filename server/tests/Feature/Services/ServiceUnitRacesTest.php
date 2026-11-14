<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Services\ServiceUnit;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Services\ConcurrentServiceUnitChange;

/**
 * Two requests on the units of one service sent together (docs/design.md SVC-12; the ServiceUnits
 * header): each runs in a process of its own, released together from a gate, so they truly meet. Of two
 * that add one number, the lock on the service's row lets one add it and answers the other that the
 * number is taken, with the index beneath never reached as a failure; a unit retired while another is
 * renumbered to its number leaves the number on one unit in use at most, and neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ServiceUnitRacesTest extends ServicesTestCase
{
    public function test_of_two_requests_sent_together_to_add_one_number_one_adds_it_and_the_other_is_told_it_is_taken(): void
    {
        $service = $this->services->service();
        $gate = 'test.gate:serviceUnitAdd-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentServiceUnitChange::command(ConcurrentServiceUnitChange::ADD, $service->public_id, 'Bay 7', $gate),
            ConcurrentServiceUnitChange::command(ConcurrentServiceUnitChange::ADD, $service->public_id, 'BAY 7', $gate),
        ]);

        sort($answers);
        $this->assertSame(['added', 'unitNumberTaken'], $answers);
        $this->assertSame(1, $this->stored(ServiceUnit::class)->where('service_id', $service->id)->count());
    }

    public function test_a_unit_retired_while_another_is_renumbered_to_its_number_leaves_the_number_on_one_unit_in_use(): void
    {
        $service = $this->services->service();
        $leaving = $this->services->unit($service, 'Bay 8');
        $moving = $this->services->unit($service, 'Bay 9');
        $gate = 'test.gate:serviceUnitRetire-'.bin2hex(random_bytes(4));

        [$retired, $renumbered] = $this->runTogether($gate, [
            ConcurrentServiceUnitChange::command(ConcurrentServiceUnitChange::RETIRE, $leaving->public_id, '', $gate),
            ConcurrentServiceUnitChange::command(ConcurrentServiceUnitChange::RENUMBER, $moving->public_id, 'Bay 8', $gate),
        ]);

        $this->assertSame('retired', $retired);
        $this->assertContains($renumbered, ['renumbered', 'unitNumberTaken']);
        $this->assertSame($renumbered === 'renumbered' ? 'Bay 8' : 'Bay 9', $this->stored(ServiceUnit::class)->whereKey($moving->id)->value('number'));
        $this->assertNotNull($this->stored(ServiceUnit::class)->whereKey($leaving->id)->value('retired_at'));
        $this->assertSame(1, $this->stored(ServiceUnit::class)->where('service_id', $service->id)->whereNull('retired_at')->count());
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
