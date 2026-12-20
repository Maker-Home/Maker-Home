<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Enums\Imports\ImportRunState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Imports\ImportRunRecord;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Imports\ImportsTestCase;
use Tests\Support\JobQueue\WriteThingJob;

/**
 * What `mh update` is told runs while it migrates (docs/design.md OPS-5): each job a worker holds, by its
 * type in words, its queue and how long, and each import run in progress, by its source and how long.
 */
final class UpdateRunningCommandTest extends ImportsTestCase
{
    public function test_a_job_a_worker_holds_and_an_import_run_in_progress_are_each_said_with_how_long(): void
    {
        $queue = 'test-'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('held'))->onQueue($queue)));
        $this->assertNotNull($this->app->make(QueueFactory::class)->connection()->pop($queue), 'A worker has taken the job.');
        $source = $this->source();
        $run = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $run);
        $this->travel(5)->minutes();

        $this->assertSame(0, Artisan::call('mh:update:running'));
        $output = Artisan::output();

        $this->assertStringContainsString("Jobs the workers hold:\n", $output);
        $this->assertStringContainsString("  Write thing job ({$queue} in the job queue), held for 5 minutes\n", $output);
        $this->assertStringContainsString("Import runs in progress:\n", $output);
        $this->assertStringContainsString('  '.$source->name().", a dry run, waiting for 5 minutes\n", $output);
    }

    public function test_nothing_running_is_said_in_one_line(): void
    {
        DB::beginTransaction();
        try {
            // What other tests of the run left held or in progress is set aside, and put back after.
            $store = $this->app->make(WorkingStore::class);
            $store->write(WorkingTable::Jobs, static fn (Builder $jobs): int => $jobs->whereNotNull('reserved_at')->delete());
            $store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $runs->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->delete());

            $this->assertSame(0, Artisan::call('mh:update:running'));
            $output = Artisan::output();
        } finally {
            DB::rollBack();
        }

        $this->assertSame("Nothing is running.\n", $output);
    }
}
