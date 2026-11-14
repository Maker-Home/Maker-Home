<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\RandomSource;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Settings\ProcessMasterKeys;
use App\Support\Payments\PaymentsQueue;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ProcessMasterKey;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Which master key each running worker and scheduler says it encrypts under (docs/design.md SEC-64,
 * R214): a worker on each turn of its loop and the scheduler at each tick write one row for their machine
 * and kind, at most once a minute; a worker that stops removes it; a process not heard from in the
 * queue's time for a claimed job is no longer counted and its row goes at the next report. A test run's
 * own processes say nothing, so a tick one test runs is not a process running for the next.
 */
final class ProcessMasterKeysTest extends TestCase
{
    /** How long a process is counted in these tests, as the settings part counts it: the queue's time and a minute. */
    public const int HEARD_WITHIN_SECONDS = 3660 + ProcessMasterKeys::REPORT_SECONDS;

    public function test_a_process_on_another_key_is_counted_while_it_is_heard_from_and_not_once_it_stops(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $old = $this->processOn(7, $machine);

        $old->report('worker');
        $listed = $this->elsewhere(8, $machine);
        $old->stopped('worker');

        $this->assertCount(1, $listed);
        $this->assertSame($machine.' worker', $listed[0]->process);
        $this->assertSame('worker', $listed[0]->kind);
        $this->assertSame(7, $listed[0]->masterVersion);
        $this->assertSame([], $this->elsewhere(8, $machine));
        $this->assertSame([], $this->elsewhere(7, $machine), 'A process on the version asked for is not on another.');
    }

    public function test_a_report_is_written_at_most_once_a_minute_and_a_process_not_heard_from_in_the_queues_time_is_not_counted(): void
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
        $this->travel(self::HEARD_WITHIN_SECONDS + 1)->seconds();
        $gone = $this->elsewhere(8, $machine);
        $this->processOn(8, 'other'.$machine)->report('worker');
        $this->travelBack();

        $this->assertEquals($first, $throttled);
        $this->assertGreaterThan($first, $again);
        $this->assertSame([], $gone);
        $this->assertSame(0, $this->app->make(WorkingStore::class)->table(WorkingTable::ProcessMasterKeys)->where('process', $machine.' scheduler')->count(), 'The next report removes the row of a process gone quiet.');
        $this->processOn(8, 'other'.$machine)->stopped('worker');
    }

    public function test_a_workers_turn_of_its_loop_and_a_schedulers_tick_say_their_key_and_a_worker_stopping_removes_its_row(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $version = $this->app->make(Keyring::class)->currentMasterVersion();
        $other = $version + 1;
        $quiet = $this->app->make(ProcessMasterKeys::class);
        $quiet->report('worker');
        $quietRows = array_filter($this->app->make(ProcessMasterKeys::class)->onAnotherKey($other), static fn (ProcessMasterKey $row): bool => $row->process === gethostname().' worker');
        $this->app->instance(ProcessMasterKeys::class, $this->processOn($version, $machine));

        Event::dispatch(new Looping('database', 'default', new WorkerOptions));
        $worker = $this->rowsOf($other, $machine.' worker');
        Event::dispatch(new WorkerStopping(0, new WorkerOptions));
        $stopped = $this->rowsOf($other, $machine.' worker');
        Event::dispatch(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        $scheduler = $this->rowsOf($other, $machine.' scheduler');
        $this->app->make(ProcessMasterKeys::class)->stopped('scheduler');

        $this->assertSame([], $quietRows, 'A test run\'s own processes say nothing.');
        $this->assertCount(1, $worker);
        $this->assertSame($version, $worker[0]->masterVersion);
        $this->assertSame([], $stopped);
        $this->assertCount(1, $scheduler);
    }

    public function test_the_payment_worker_says_its_key_on_each_turn_of_its_loop_as_the_other_workers_do(): void
    {
        $machine = 'machine'.bin2hex(random_bytes(6));
        $version = $this->app->make(Keyring::class)->currentMasterVersion();
        $this->app->instance(ProcessMasterKeys::class, $this->processOn($version, $machine));

        Event::dispatch(new Looping('database', PaymentsQueue::PROVIDER_CALLS, new WorkerOptions));
        $worker = $this->rowsOf($version + 1, $machine.' worker');
        Event::dispatch(new WorkerStopping(0, new WorkerOptions));
        $stopped = $this->rowsOf($version + 1, $machine.' worker');

        $this->assertCount(1, $worker, 'The worker that writes a saved method\'s token is counted before a key may leave.');
        $this->assertSame($version, $worker[0]->masterVersion);
        $this->assertSame([], $stopped);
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

        return new ProcessMasterKeys($this->app->make(WorkingStore::class), $keyring, $this->app->make(ClockInterface::class), $machine, self::HEARD_WITHIN_SECONDS);
    }

    /**
     * The processes of one machine on another key than the one given.
     *
     * @param  int  $version  The version every process should be on.
     * @param  string  $machine  The machine.
     * @return list<ProcessMasterKey>
     */
    private function elsewhere(int $version, string $machine): array
    {
        return array_values(array_filter(
            $this->app->make(ProcessMasterKeys::class)->onAnotherKey($version),
            static fn (ProcessMasterKey $process): bool => str_starts_with($process->process, $machine.' '),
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
