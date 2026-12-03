<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\PluginState;
use App\Enums\WorkingTable;
use App\Jobs\Imports\RunImport;
use App\Jobs\Imports\StartDueImportRuns;
use App\Services\Audit\WorkingStore;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\JobQueue\LongQueue;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The built-in job that starts the import run due for each source in use (docs/design.md MIG-6, OPS-12):
 * none for a source that is off; a full run where none has finished, an incremental run once the
 * minutes have passed since the newest run began, and a full run once the days have passed or while the
 * newest full run's comparison counts invoices or payments still to bring; never while a run of the source waits or
 * runs, a mirror's among them, and a run whose worker stopped is failed and the due run started. Each run it
 * starts writes what it reads, is queued to the long worker and has nobody as its starter.
 */
final class StartDueImportRunsTest extends ImportsTestCase
{
    public function test_a_source_in_use_gets_a_full_run_queued_to_the_long_worker_with_nobody_as_its_starter_and_one_that_is_off_gets_none(): void
    {
        $source = $this->source();
        $off = $this->source();
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($off, PluginState::Off)));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        $this->tick();

        $this->assertSame(0, DB::table('import_runs')->where('plugin_id', $off->recordId)->count(), 'A source that is off is not scheduled.');
        $started = $this->newestOf($source->recordId);
        $this->assertSame([ImportRunType::Full, false, ImportRunState::Waiting, null], [$started->type, $started->dryRun, $started->state, $started->startedByPerson]);
        $job = DB::table('jobs')->orderByDesc('id')->first();
        $this->assertNotNull($job);
        $this->assertSame(LongQueue::CONNECTION, $job->queue);
        $this->assertSame(RunImport::class, json_decode((string) $job->payload, true)['displayName']);
    }

    public function test_an_incremental_run_is_due_once_the_minutes_have_passed_and_a_full_run_once_the_days_have(): void
    {
        $source = $this->source();
        $full = $this->importFrom($source);

        $this->tick();
        $soon = $this->newestOf($source->recordId);
        $this->travel(15)->minutes();
        $this->tick();
        $incremental = $this->newestOf($source->recordId);
        $this->app->make(ImportEngine::class)->run($incremental->publicId->value);
        $this->travel(7)->days();
        $this->tick();
        $later = $this->newestOf($source->recordId);

        $this->assertSame($full->id, $soon->id, 'Nothing is due before the minutes have passed.');
        $this->assertSame(ImportRunType::Incremental, $incremental->type);
        $this->assertSame(ImportRunState::Finished, $this->reread($incremental)->state);
        $this->assertNotSame($incremental->id, $later->id);
        $this->assertSame(ImportRunType::Full, $later->type);
    }

    public function test_a_full_run_that_left_documents_to_bring_is_followed_by_another_full_run(): void
    {
        $source = $this->source();
        $full = $this->importFrom($source);
        // A full run that leaves documents to bring needs a source larger than a run's share; its line is written as the run writes it.
        $this->app->make(WorkingStore::class)->write(WorkingTable::ImportComparisonRows, static fn (Builder $rows): bool => $rows->insert(['import_run_id' => $full->id, 'position' => 99, 'measure' => MoneyImport::INVOICES_TO_BRING, 'source_figure' => 4, 'here_figure' => 0, 'created_at' => now(), 'updated_at' => now()]));
        $this->travel(15)->minutes();

        $this->tick();

        $next = $this->newestOf($source->recordId);
        $this->assertNotSame($full->id, $next->id);
        $this->assertSame(ImportRunType::Full, $next->type, 'However few days have passed.');
    }

    public function test_nothing_starts_while_a_run_of_the_source_waits_and_a_run_whose_worker_stopped_is_failed_and_the_due_run_started(): void
    {
        $source = $this->source();
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);

        $this->tick();
        $this->assertSame($waiting->id, $this->newestOf($source->recordId)->id, 'A run that waits, a mirror\'s or a person\'s, holds the schedule back.');
        // A worker took it and stopped: it holds no run lock now.
        $this->assertNotNull($this->runs()->markRunning($waiting));
        $this->tick();

        $this->assertSame(ImportRunState::Failed, $this->reread($waiting)->state, 'Nobody holds its run lock, so its worker stopped.');
        $started = $this->newestOf($source->recordId);
        $this->assertNotSame($waiting->id, $started->id);
        $this->assertSame([ImportRunType::Full, ImportRunState::Waiting], [$started->type, $started->state]);
    }

    public function test_it_is_schedulable_without_parameters_and_the_schedule_runs_it_every_minute(): void
    {
        $this->assertSame(StartDueImportRuns::class, $this->app->make(SchedulableJobs::class)->find(StartDueImportRuns::key()));
        $this->assertSame([], StartDueImportRuns::parameters());
        $events = array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => $event->description === StartDueImportRuns::key());

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', array_values($events)[0]->expression);
    }

    /**
     * Run the job once, as the tick does.
     */
    private function tick(): void
    {
        $this->app->call([new StartDueImportRuns, 'handle']);
    }

    /**
     * The newest run of a source, as stored.
     *
     * @param  ?int  $pluginId  The source's plugin record.
     */
    private function newestOf(?int $pluginId): ImportRunRecord
    {
        $id = DB::table('import_runs')->where('plugin_id', $pluginId)->orderByDesc('id')->value('public_id');
        $run = $this->runs()->find((string) $id);
        $this->assertNotNull($run);

        return $run;
    }
}
