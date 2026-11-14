<?php

declare(strict_types=1);

namespace Tests\Feature\Production;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\DeferredStepScheduler;
use App\Enums\DeferredStepState;
use App\Jobs\Scheduling\RunDeferredSteps;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepStore;
use App\Services\Scheduling\ScheduledJobs;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\TestCase;

/**
 * What `mh update`'s resume meets in `mh db upgrade` (docs/design.md OPS-5, OPS-11): which deferred steps
 * to schedule is read from the stored rows, so a migration applied by a process that died before it
 * scheduled its steps has them scheduled by the next upgrade, though that one finds nothing pending, and
 * a migration whose steps already wait on a scheduled job is not given a second.
 */
final class UpgradeAfterAKillTest extends TestCase
{
    /** The migration whose steps are left waiting. */
    private const string MIGRATION = '2026_11_14_900001_production_steps_left_waiting';

    /** The application's own migration with deferred steps, which the scheduler can see. */
    private const string APPLICATION_MIGRATION = '2026_11_13_011200_index_the_changes_of_audit_entries';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DatabaseHostDisk::class, new FakeDatabaseHostDisk(100 * 1073741824));
    }

    public function test_steps_recorded_by_a_process_that_died_before_scheduling_them_are_scheduled_by_the_next_upgrade(): void
    {
        $folder = __DIR__.'/migrations/stepsLeftWaiting';
        // A process applies the migration, and its steps are recorded with it; it dies before scheduling them.
        $console = $this->app->make(Kernel::class);
        $this->assertSame(0, $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => [$folder], '--realpath' => true, '--force' => true])));
        $this->assertSame([DeferredStepState::Waiting, DeferredStepState::Waiting], $this->states());
        $this->assertSame(0, DB::table('production_steps_left_waiting')->count());

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$folder]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('The deferred steps of '.self::MIGRATION.' were run now', $output);
        $this->assertSame([DeferredStepState::Succeeded, DeferredStepState::Succeeded], $this->states());
        $this->assertSame(1, DB::table('production_steps_left_waiting')->count());

        [$again, $againOutput] = $this->runCommand('mh:db:upgrade', ['--path' => [$folder]]);
        $this->assertSame(0, $again, $againOutput);
        $this->assertStringNotContainsString(self::MIGRATION, $againOutput, 'Steps that ran are not scheduled again.');
        $this->assertSame(1, DB::table('production_steps_left_waiting')->count());
    }

    public function test_a_migration_whose_steps_already_wait_on_a_scheduled_job_is_not_given_a_second(): void
    {
        $scheduler = $this->app->make(DeferredStepScheduler::class);

        $scheduler->schedule(self::APPLICATION_MIGRATION);
        $lines = $scheduler->schedule(self::APPLICATION_MIGRATION);

        $this->assertStringContainsString('already scheduled', implode("\n", $lines));
        $this->assertCount(1, $this->waitingJobs(false));
        $scheduler->schedule(self::APPLICATION_MIGRATION, true);
        $scheduler->schedule(self::APPLICATION_MIGRATION, true);
        $this->assertCount(1, $this->waitingJobs(true), 'Every step again is another run, scheduled once.');
    }

    /**
     * The state of each row of the migration's steps, steps first.
     *
     * @return list<DeferredStepState>
     */
    private function states(): array
    {
        return array_map(static fn (object $row): DeferredStepState => $row->state, $this->app->make(DeferredStepStore::class)->rows(self::MIGRATION));
    }

    /**
     * The one-off rows that run the application migration's steps.
     *
     * @param  bool  $everyStepAgain  Whether the rows asked for are those that run every step again.
     * @return list<ScheduledJob>
     */
    private function waitingJobs(bool $everyStepAgain): array
    {
        return array_values(array_filter(
            $this->app->make(ScheduledJobs::class)->all()->all(),
            static fn (ScheduledJob $row): bool => $row->job === RunDeferredSteps::key() && ($row->parameters['migration'] ?? null) === self::APPLICATION_MIGRATION
                && ($row->parameters['everyStepAgain'] ?? false) === $everyStepAgain,
        ));
    }
}
