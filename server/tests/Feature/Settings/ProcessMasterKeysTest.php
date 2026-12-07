<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\RandomSource;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Settings\ProcessMasterKeys;
use App\Support\Imports\ImportSettings;
use App\Support\JobQueue\LongQueue;
use App\Support\Payments\PaymentsQueue;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ProcessMasterKey;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\Settings\AbsentTableConnections;
use Tests\Support\Settings\RunningProcesses;
use Tests\TestCase;

/**
 * Which master key each running worker and scheduler says it encrypts under (docs/design.md SEC-64,
 * R214): a worker on each turn of its loop, naming its queue connection, and the scheduler at each tick
 * write one row for their machine and type, at most once a minute. A row is counted for as long as its
 * own connection could still hand a claimed job on, a report's interval beyond, whether its process
 * stopped or not, and goes at the next report once it has aged out. The bound service counts every
 * connection past its `retry_after`, so a worker in an hour's import run is still counted. A test run's
 * own processes say nothing, so a tick one test runs is not a process running for the next; each test
 * here starts from no process heard from.
 */
final class ProcessMasterKeysTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        RunningProcesses::none($this->app);
    }

    public function test_a_process_on_another_key_is_counted_after_it_stops_until_its_row_ages_out(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $old = $this->processOn(7, $machine);

        $old->report('worker', 'database');
        $listed = $this->elsewhere(8, $machine);
        Event::dispatch(new WorkerStopping(0, new WorkerOptions));
        $stopped = $this->elsewhere(8, $machine);
        $this->travel($this->bound()->countedForSeconds('database') + 1)->seconds();
        $agedOut = $this->elsewhere(8, $machine);
        $this->travelBack();

        $this->assertCount(1, $listed);
        $this->assertSame($machine.' worker', $listed[0]->process);
        $this->assertSame('worker', $listed[0]->type);
        $this->assertSame('database', $listed[0]->connection);
        $this->assertSame(7, $listed[0]->masterVersion);
        $this->assertCount(1, $stopped, 'A stopped container keeps the environment it was made with, so its row stays.');
        $this->assertSame([], $agedOut);
        $this->assertSame([], $this->elsewhere(7, $machine), 'A process on the version asked for is not on another.');
    }

    public function test_a_report_is_written_at_most_once_a_minute_and_a_process_not_heard_from_in_its_time_is_not_counted_and_goes(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $old = $this->processOn(7, $machine);
        $old->report('scheduler');
        $first = $this->elsewhere(8, $machine)[0]->seenAt;

        $this->travel(30)->seconds();
        $old->report('scheduler');
        $throttled = $this->elsewhere(8, $machine)[0]->seenAt;
        $this->travel(31)->seconds();
        $old->report('scheduler');
        $again = $this->elsewhere(8, $machine)[0]->seenAt;
        $this->travel($this->bound()->countedForSeconds(null) + 1)->seconds();
        $gone = $this->elsewhere(8, $machine);
        $this->processOn(8, 'other'.$machine)->report('worker', 'database');
        $this->travelBack();

        $this->assertEquals($first, $throttled);
        $this->assertGreaterThan($first, $again);
        $this->assertSame([], $gone);
        $this->assertSame(0, $this->app->make(WorkingStore::class)->table(WorkingTable::ProcessMasterKeys)->where('process', $machine.' scheduler')->count(), 'The next report removes the row of a process gone quiet.');
    }

    public function test_the_bound_service_counts_a_process_past_the_hand_on_time_of_every_job_queue_connection(): void
    {
        $connections = config('queue.connections');
        $this->assertIsArray($connections);
        $bound = $this->bound();

        $this->assertArrayHasKey(LongQueue::CONNECTION, $connections, 'The long jobs have a connection of their own.');
        foreach ($connections as $name => $connection) {
            $this->assertIsArray($connection);
            $this->assertIsInt($connection['retry_after'] ?? null);
            $this->assertGreaterThan($connection['retry_after'], $bound->countedForSeconds((string) $name), "A worker on {$name} is counted for as long as a job there can run.");
        }
        $this->assertGreaterThan(ImportSettings::MOST_RUN_SECONDS, $bound->countedForSeconds(LongQueue::CONNECTION));
        $longest = 0;
        foreach ($connections as $connection) {
            $longest = is_array($connection) && is_int($connection['retry_after'] ?? null) ? max($longest, $connection['retry_after']) : $longest;
        }
        $this->assertGreaterThan($longest, $bound->countedForSeconds('aConnectionNotKnown'), 'A connection not known is counted for the longest.');
    }

    public function test_a_long_worker_on_the_old_key_last_heard_from_well_into_a_run_is_still_listed_and_a_default_worker_that_quiet_is_not(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $this->processOn(7, $machine.'-long')->report('worker', LongQueue::CONNECTION);
        $this->processOn(7, $machine.'-default')->report('worker', 'database');

        $this->travel(300)->seconds();
        $atFiveMinutes = $this->elsewhere(8, $machine);
        $this->travel(2_700)->seconds();
        $atFiftyMinutes = $this->elsewhere(8, $machine);
        $this->travelBack();

        $this->assertSame([$machine.'-long worker'], array_map(static fn (ProcessMasterKey $process): string => $process->process, $atFiveMinutes), 'The bound service still lists the long worker five minutes into its run.');
        $this->assertSame([$machine.'-long worker'], array_map(static fn (ProcessMasterKey $process): string => $process->process, $atFiftyMinutes), 'And 3,000 seconds into it.');
    }

    public function test_a_workers_turn_of_its_loop_and_a_schedulers_tick_say_their_key_and_connection(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $version = $this->app->make(Keyring::class)->currentMasterVersion();
        $other = $version + 1;
        $quiet = $this->app->make(ProcessMasterKeys::class);
        $quiet->report('worker', 'database');
        $quietRows = $this->app->make(ProcessMasterKeys::class)->heard();
        $this->app->instance(ProcessMasterKeys::class, $this->processOn($version, $machine));

        Event::dispatch(new Looping(LongQueue::CONNECTION, LongQueue::CONNECTION, new WorkerOptions));
        $worker = $this->rowsOf($other, $machine.' worker');
        Event::dispatch(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        $scheduler = $this->rowsOf($other, $machine.' scheduler');

        $this->assertSame([], $quietRows, 'A test run\'s own processes say nothing.');
        $this->assertCount(1, $worker);
        $this->assertSame($version, $worker[0]->masterVersion);
        $this->assertSame(LongQueue::CONNECTION, $worker[0]->connection);
        $this->assertCount(1, $scheduler);
        $this->assertNull($scheduler[0]->connection);
    }

    public function test_the_payment_worker_says_its_key_on_each_turn_of_its_loop_as_the_other_workers_do(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $version = $this->app->make(Keyring::class)->currentMasterVersion();
        $this->app->instance(ProcessMasterKeys::class, $this->processOn($version, $machine));

        Event::dispatch(new Looping('database', PaymentsQueue::PLUGIN_CALLS, new WorkerOptions));
        $worker = $this->rowsOf($version + 1, $machine.' worker');

        $this->assertCount(1, $worker, 'The worker that writes a saved method\'s token is counted before a key may leave.');
        $this->assertSame($version, $worker[0]->masterVersion);
    }

    public function test_with_no_table_a_read_says_so_and_names_no_process(): void
    {
        $this->processOn(7, 'machine'.bin2hex(random_bytes(6)))->report('worker', 'database');
        $absent = new AbsentTableConnections(DB::connection());
        $keyring = new Keyring(MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));
        $missing = new ProcessMasterKeys(new WorkingStore($absent), $keyring, $this->app->make(ClockInterface::class), 'machine', ['database' => 180], 'database');

        $this->assertNull($missing->heard());
        $this->assertSame([], $missing->onAnotherKey(8));
    }

    /**
     * The service the settings part binds.
     */
    private function bound(): ProcessMasterKeys
    {
        return $this->app->make(ProcessMasterKeys::class);
    }

    /**
     * A process on another machine, on a master key of the given version.
     *
     * @param  int  $version  The master key's version.
     * @param  string  $machine  Its machine's name.
     */
    private function processOn(int $version, string $machine): ProcessMasterKeys
    {
        $keyring = new Keyring(MasterKey::fromText($version.':'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));

        return RunningProcesses::process($this->app, $keyring, $machine);
    }

    /**
     * The processes whose machine's name begins with the one given on another key than the one given, as
     * the bound service reads them.
     *
     * @param  int  $version  The version every process should be on.
     * @param  string  $machine  The machine's name, or its start.
     * @return list<ProcessMasterKey>
     */
    private function elsewhere(int $version, string $machine): array
    {
        return array_values(array_filter(
            $this->bound()->onAnotherKey($version),
            static fn (ProcessMasterKey $process): bool => str_starts_with($process->process, $machine),
        ));
    }

    /**
     * The row of one process, read as on another key than one it is not on.
     *
     * @param  int  $notVersion  A version the process is not on.
     * @param  string  $process  The process's row name.
     * @return list<ProcessMasterKey>
     */
    private function rowsOf(int $notVersion, string $process): array
    {
        return array_values(array_filter(
            $this->app->make(ProcessMasterKeys::class)->onAnotherKey($notVersion),
            static fn (ProcessMasterKey $row): bool => $row->process === $process,
        ));
    }
}
